- `remove_tag` campaign action - the counterpart of `add_tag`: removes the listed tags from the
  customer (e.g. drop a "cart abandoner" tag once they order). Tags the customer doesn't have are
  skipped. Shares `add_tag`'s param handling via `AbstractTagListAction`.
