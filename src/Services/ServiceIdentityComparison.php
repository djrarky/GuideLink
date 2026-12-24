<?php

namespace AppLocalPlugins\GuideLink\Services;

use AppLocalPlugins\GuideLink\Support\ChannelAttributes;
use AppLocalPlugins\GuideLink\Support\MatchDecision;

/** Compare two guide snapshots and describe how the existing matcher handled each transition. */
final class ServiceIdentityComparison
{
    /** Do not store provider identifiers, URLs or credentials in the observation table. */
    public static function providerKey(?string $uuid, array $original): string
    {
        return hash('sha256', json_encode([
            $uuid, $original['source_id'] ?? null, $original['stream_id'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /** Detect provider relabelling independently of stable stream identifiers. */
    public static function providerLabels(array $state): ?string
    {
        $title = $state['title'] ?? '';
        $name = $state['name'] ?? '';

        return trim($title) === '' && trim($name) === ''
            ? null : hash('sha256', json_encode([$title, $name], JSON_THROW_ON_ERROR));
    }

    /** Services are keyed by SID, matches by playlist channel ID. */
    public function changes(array $previous, array $current, array $matches, array $streams): array
    {
        if ($previous === []) {
            return [];
        }

        $active = array_filter($previous, fn (array $row): bool => $row['missing_since'] === null);
        $oldSlots = array_column($active, null, 'channel_number');
        $newSlots = array_column($current, null, 'channel_number');
        $rows = [];
        foreach ($current as $sid => $service) {
            $prior = $previous[$sid] ?? null;
            $occupant = $oldSlots[$service['channel_number']] ?? null;
            if ($occupant && ! isset($current[$occupant['service_id']])) {
                $rows[] = $this->event('replaced', $occupant, $service, $matches, $streams);
                if (! $prior) {
                    continue;
                }
            }

            $status = match (true) {
                ! $prior => 'added',
                $prior['missing_since'] !== null => 'returned',
                (int) $prior['channel_number'] !== $service['channel_number'] => 'moved',
                $prior['guide_name'] !== $service['guide_name'] => 'renamed',
                $prior['source_name'] !== $service['source_name'] => 'listing_changed',
                default => null,
            };
            if ($status) {
                $rows[] = $this->event($status, $prior, $service, $matches, $streams);
            }
        }
        foreach (array_diff_key($active, $current) as $prior) {
            if (! isset($newSlots[$prior['channel_number']])) {
                $rows[] = $this->event('missing', $prior, null, $matches, $streams);
            }
        }

        return $rows;
    }

    private function event(string $status, ?array $prior, ?array $service, array $matches, array $streams): array
    {
        $outcomes = $reasons = [];
        $edited = 0;
        foreach ($prior['confirmed_streams'] ?? [] as $id => $binding) {
            $match = $matches[$id] ?? null;
            $outcome = match (true) {
                ! $match => 'out_of_scope_or_absent',
                self::providerKey($match['channel_uuid'], $match['_decision_state']) !== $binding['provider_key'] => 'provider_key_changed',
                ! MatchDecision::isConfirmed($match['decision']) => $match['decision'],
                isset($streams[$prior['service_id']][$id]) => 'same_service',
                default => 'different_service',
            };
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            if ($match && $outcome !== 'provider_key_changed') {
                foreach ($binding['managed'] as $field => $value) {
                    if (! ChannelAttributes::sameValue($field, $match['_decision_state'][$field] ?? null, $value)) {
                        $edited++;
                        break;
                    }
                }
            }
            if ($match && $match['decision'] === 'needs_review') {
                $reason = $match['exclusion_reason'] ?: $match['review_reason'];
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }

        $fields = array_flip(['service_id', 'channel_number', 'stream_id', 'guide_name', 'source_name']);

        return [
            'status' => $status,
            'channel_number' => $prior['channel_number'] ?? null,
            'title' => $prior['guide_name'] ?? null,
            'source_number' => $service['channel_number'] ?? null,
            'source_name' => $service['guide_name'] ?? null,
            'matched_on' => 'Sky SID '.($prior['service_id'] ?? '—').' → '.($service['service_id'] ?? '—'),
            'before' => $prior ? array_intersect_key($prior, $fields) : null,
            'after' => $service,
            'previous_streams' => $outcomes,
            'streams_with_changed_metadata' => $edited,
            'review_reasons' => $reasons,
        ];
    }
}
