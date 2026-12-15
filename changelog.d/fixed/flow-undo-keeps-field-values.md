- Flow editor undo/redo no longer resets what was typed into node fields (type, params, delay) to
  their page-load values: each snapshot now carries the nodes' current field state, and field
  edits are undo steps of their own. Ctrl/Cmd+Z inside a node's text field is left to the
  browser's own text undo instead of stepping the whole canvas back.
