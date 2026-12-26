// The editor has static action forms. Load Sky regions supplies the current
// numbers, and an empty optional field on Edit leaves the saved value alone.
export function profileActions(target) {
  const choice = (id, label) => ({ id, label, type: 'select', options: { yes: 'Yes', no: 'No' } })
  const list = (id, label, help = 'One entry per line.') => ({
    id, label, type: 'textarea', helper_text: help + ' Leave blank to keep or enter - to clear.',
  })
  const score = (id, label) => ({ id, label, type: 'number', min: 0, max: 100 })
  const fields = [
    { id: 'profile_name', type: 'text', label: 'Profile name' },
    choice('bundled', 'Use bundled Sky UK aliases (default Yes)'),
    list('aliases', 'Custom aliases', 'Replace with one XMLTV ID = alias per line, e.g. 310.uk = My Cinema.'),
    list('include_group_prefixes', 'Include group prefixes'),
    choice('include_managed_groups', 'Include managed groups (default Yes)'),
    choice('disable_other_groups', 'Quarantine unmatched feeds (default No)'),
    list('preserve_groups', 'Preserve groups by exact name'),
    list('exclude_group_regex', 'Exclude groups by regular expression'),
    list('preserve_group_name_regex', 'Preserve groups by regular expression'),
    list('preserve_channel_title_regex', 'Preserve channel titles by regular expression'),
    score('fuzzy_threshold', 'Fuzzy match threshold (default 90)'),
    score('min_auto_score', 'Minimum automatic score (default 90)'),
    score('min_auto_margin', 'Minimum winning margin (default 12)'),
  ]
  return [
    { id: 'load_regions', label: 'Load Sky regions', dry_run: false, fields: [], requires_confirmation: true,
      description: 'Uses the shared TV Channel Lists cache or makes one request using the configured download method.' },
    { id: 'create_profile', label: 'Create profile', dry_run: false, fields: [...target, ...fields] },
    { id: 'view_profile', label: 'View profile', dry_run: true, fields: target },
    { id: 'edit_profile', label: 'Edit profile', dry_run: false, fields: [
      ...target,
      { id: 'revision', type: 'number', required: true, min: 1, label: 'Revision from View profile' },
      { id: 'new_region', type: 'number', min: 1, label: 'New Sky region number',
        helper_text: 'Leave blank to keep this region. Moving a profile does not change the schedule.' },
      ...fields,
    ] },
  ]
}
