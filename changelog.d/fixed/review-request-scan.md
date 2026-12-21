- Review requests: the hourly check does nothing when no campaign uses the "review request due"
  trigger (it used to log every completed order anyway, ~90 s on the first run on a large store),
  and when one does, each run stops after about four minutes and continues on the next.
