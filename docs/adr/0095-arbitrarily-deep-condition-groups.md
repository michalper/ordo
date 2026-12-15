# ADR 0095: Arbitrarily deep condition groups (lift the one-level limit)

## Status

Accepted.

## Context

`CLAUDE.md`/`docs/ARCHITECTURE.md` documented segment/campaign condition groups as "AND-joined,
with one level of `{"logic": "all"|"any"}` group nesting". Re-checking the actual evaluation code
(`Model/Condition/GroupWalker.php::walkGroup()`) found that claim was already false at the model
layer: `walkGroup()` recurses into `walk()` unconditionally whenever it sees a `type === 'group'`
item, with no depth check anywhere - `ConditionGroupEvaluator`, `SegmentMemberResolver`,
`CampaignDispatcher`, and `Model/Campaign/ExitConditionSpecs` (the hand-JSON `exit_conditions`
field) all inherit that same unbounded recursion. `Test/Fuzz/group_walker_target.php` had already
fuzz-tested this to ~150 levels with no crash or meaningful slowdown - the only real ceiling is
PHP's own `json_decode()` default max depth (512).

The "one level" limit that actually existed was narrower and purely incidental:
`view/adminhtml/web/js/segment-group-modal.js::readTypeOptions()` excluded `"group"` from a nested
row's own Type dropdown (a UI choice, explicitly commented as such), and
`Model/Segment/SegmentSaveProcessor::normalizeGroupRow()` /
`Model/Segment/DataProvider::loadGroupRow()` were written non-recursively to match that UI
assumption - not because a deeper tree was known to be unsafe.

## Decision

- **Lift the UI/save/load restriction instead of adding a depth limit to the walker.** The walker
  was already safe for arbitrary depth and already fuzz-tested for it; adding a `MAX_DEPTH`
  constant anywhere would be a regression in capability, not a safety improvement.
- **`SegmentSaveProcessor::normalizeGroupRow()`** is refactored into a recursive
  `buildGroupConditions()`: a nested row whose own `type === 'group'` is built by calling
  `buildGroupConditions()` again on itself (reading its own `group_logic`/`group_conditions_json`
  keys, the same shape every row - nested or not - already carries), instead of being treated as
  an unrecognized leaf type.
- **`DataProvider::loadGroupRow()`** is made correspondingly recursive on the read/edit-reload
  side, so a saved deep tree reconstructs into the form instead of silently losing everything past
  the first level on the next edit.
- **`segment-group-modal.js`**: `readTypeOptions()` no longer excludes `"group"`; a new
  `buildGroupPanel()` renders a nested row's own "Group matches" selector + rows panel
  recursively, reusing `appendInlineRow()`/`readRows()` at every depth. There is no hidden
  `<textarea>` at a nested level (only the outermost group row is a real dynamicRows field), so
  every add/delete/change at any depth calls the *same* outermost `sync` callback, threaded
  unchanged through every level of recursion, rather than each level trying to maintain its own
  independent hidden field.
- **Campaigns are out of scope.** `campaign-flow-editor.js` (Drawflow) has no group-UI concept at
  all today - only a flat AND/OR list plus the separate `exit_conditions` raw-JSON field, which
  already had no depth limit (it's hand-typed JSON, never passed through the UI-level
  restriction). Adding group UI to the Drawflow canvas is a separate, materially larger feature
  and isn't implied by lifting this restriction.
  (Later added in `docs/adr/0098-flow-editor-condition-groups.md`.)
- **No schema change.** A nested group still reuses the existing row's own `params` text column -
  there was never a parent/child group table to redesign.

## Consequences

- `Model/Segment/SegmentSaveProcessor::MAX_CONDITIONS_PER_LIST` (10) still applies per list at
  every depth (each group's own `conditions` array, however deep, is still capped independently) -
  unchanged, just now also enforced recursively rather than only at the first nested level.
- `CLAUDE.md`/`docs/ARCHITECTURE.md` updated to say "arbitrarily deep" instead of "one level of
  nesting" for segment conditions.
- A segment saved before this change (necessarily depth <= 1, since the UI couldn't produce
  anything deeper) round-trips identically - `buildGroupConditions()`'s recursive case is only
  reached when a nested row's own `type` is `'group'`, which was never possible to produce before.
