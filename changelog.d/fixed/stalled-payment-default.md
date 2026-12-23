- The stalled payment reminder is now sent after 4 hours by default instead of 24. Magento cancels
  unpaid orders on its own after 8 hours, so with the old default nobody ever got the reminder. A
  value you saved yourself is not changed: if it is above Magento's "Pending Payment Order Lifetime",
  lower it. The setting's description now explains this.
