- A unit test now fails when a translation file lists the same text twice. Magento silently uses
  the later row, so a duplicate could change an existing label's translation unnoticed.
