# ADR 0098: Condition groups in the campaign Flow editor

## Status

Accepted.

## Context

The campaign Flow (Drawflow) editor only offered a flat condition list, joined by the campaign's
single AND/OR `condition_logic`. A store that wanted "tagged VIP **or** order total ≥ 100, **and**
subscribed to the newsletter" had to split it into two campaigns. The backend already supported
more: `CampaignDispatcher` evaluates a reserved `group` condition row (`{"logic", "conditions"}`
params, arbitrarily deep) through `GroupWalker`, and `CampaignImporter` already accepts it -
segments have had the UI for it since ADR 0095. Only the Flow editor and the admin save path were
missing.

## Decision

- **A group is one condition node, not a shape of the graph.** The Flow canvas stays a linear
  trigger → conditions → actions chain; a "Group (nested AND/OR)" condition node renders its own
  All/Any selector plus rows inside the node, and a row can itself be a group. The rejected
  alternative - expressing OR as parallel branches on the canvas - would have needed a new
  connection-level logic model and a new evaluation path in the dispatcher, while the node-level
  group reuses the exact `{"logic", "conditions"}` shape the dispatcher, importer and segments
  already share.
- **Nested widgets don't use `data-field`.** `collectNodeFields()` posts every `[data-field]` in a
  node, so the group editor keeps its rows in memory and writes them into two hidden fields
  (`group_logic`, `group_conditions_json`) - the same pattern as the split-variant editor.
- **One save normalizer for campaigns and segments.** The recursive "rows → `{logic, conditions}`"
  conversion moved from `SegmentSaveProcessor` into `Model\Condition\GroupRowNormalizer`, used by
  both save processors, so the 10-rows-per-list cap and the malformed-row handling can't drift
  apart.
- **An empty group blocks saving in the editor.** An empty group evaluates to false at dispatch
  (`BooleanGroupCombineStrategy::emptyGroupValue()`), so a campaign containing one would silently
  never run. The editor highlights the node and refuses "Apply" instead.
- **A group node is drawn wider (300px vs. 210px)** so a nested row's type select and fields stay
  readable, and the saved-flow layout leaves correspondingly more room after it.

## Consequences

- Undo/redo and node duplication don't restore unsaved edits *inside* a group (only the node
  itself) - the same known limitation as the split-variant editor.
- No schema change: the group still lives in `ordo_campaign_condition.params`.
