- Tagging many customers at once no longer holds back campaigns started by a new order or
  registration: bulk triggers now wait in their own queue,
  `ordo.automation.campaign.dispatch_bulk`. If you list queue consumers by hand (in `env.php` or a
  process manager), add this one; with Magento's default setup there is nothing to do.
