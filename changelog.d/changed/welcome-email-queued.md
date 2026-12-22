- Registration no longer waits for the welcome email: it is sent in the background by a new queue,
  `ordo.automation.email`, usually within a minute. If you list queue consumers by hand (in
  `env.php` or a process manager), add this one or the email will not be sent; with Magento's
  default setup there is nothing to do.
