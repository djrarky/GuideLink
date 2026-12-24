<?php

namespace AppLocalPlugins\GuideLink\Services;

use App\Models\Channel;
use AppLocalPlugins\GuideLink\Support\ChannelAttributes;

/** One validated guide and its last successful baseline, scoped to one playlist. */
final readonly class ServiceIdentitySnapshot
{
    private array $byNumber;

    public function __construct(
        public array $summary,
        public array $scope = [],
        public array $services = [],
        private array $previous = [],
    ) {
        $this->byNumber = array_column($services, 'service_id', 'channel_number');
    }

    /**
     * Only a previously confirmed feed with both labels written by GuideLink
     * can carry a name across a rebrand. A slot, a SID or a custom ID alone
     * says nothing about which provider stream is playing there.
     *
     * @return array{sid: string, previous_name: string, same_labels: bool}|null
     */
    public function binding(Channel $channel, array $source): ?array
    {
        $number = $source['number'];
        $sid = $this->byNumber[$number] ?? null;
        $prior = $this->previous[$sid] ?? null;
        if (! $prior || $prior['missing_since'] !== null || (int) $prior['channel_number'] !== $number
            || $prior['stream_id'] !== $source['stream_id'] || $this->services[$sid]['stream_id'] !== $source['stream_id']
            || $this->services[$sid]['source_name'] !== $source['name'] || ! $prior['source_name']
            || ! ($source['guide_valid'] ?? false) || ! empty($source['regional_names'])) {
            return null;
        }

        // A raw guide ID can name the other member of an HD/UHD pair.
        // That service is outside the selected name index.
        if (preg_match('/^([1-9][0-9]*)\.uk$/D', (string) $channel->stream_id, $slot)
            && isset($this->byNumber[$slot[1]]) && $this->byNumber[$slot[1]] !== $sid) {
            return null;
        }

        $binding = $prior['confirmed_streams'][$channel->id] ?? null;
        $managed = $binding['managed'] ?? [];
        $state = ChannelAttributes::decisionState($channel);
        if (($managed['title_custom'] ?? null) !== $prior['source_name']
            || ($managed['name_custom'] ?? null) !== $prior['source_name']
            || ($state['stream_id_custom'] ?? null) !== $source['stream_id']
            || ! ChannelAttributes::sameValue('channel', $state['channel'] ?? null, $number)
            || ($binding['provider_key'] ?? null) !== ServiceIdentityComparison::providerKey($channel->uuid, $state)) {
            return null;
        }
        foreach ($managed as $field => $value) {
            if (! ChannelAttributes::sameValue($field, $state[$field] ?? null, $value)) {
                return null;
            }
        }

        return [
            'sid' => $sid,
            'previous_name' => $prior['source_name'],
            'same_labels' => isset($binding['provider_labels'])
                && $binding['provider_labels'] === ServiceIdentityComparison::providerLabels($state),
        ];
    }
}
