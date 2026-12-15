- Condition groups in the campaign Flow editor - a "Group (nested AND/OR)" condition node holds
  its own rows matched with All (AND) or Any (OR), and a row can itself be a group, so a campaign
  can say e.g. "tagged VIP **or** order total ≥ 100" without a second campaign. Saving rejects an
  empty group (it would never match). See `docs/adr/0098-flow-editor-condition-groups.md`.
