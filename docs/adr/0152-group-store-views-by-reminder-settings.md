# ADR 0152: Reminder crons run once per group of store views with the same settings

## Status

Accepted.

## Context

Reminder settings (on/off, delay, limits) can be set per website and store view, but a cron run has no
store view of its own. Most reminder crons read the settings once, so the default store view's values
applied to every customer: a feature switched off for one store still sent there, and one switched on
only for a second store never sent.

## Decision

`Model\Cron\StoreSettingGroups` reads the settings of every store view, leaves out the ones where the
feature is off, and groups the rest by equal settings. The cron runs its query once per group, filtered
to the group's store views. The store view is the order's or cart's own, or the
customer's (`Model\Cron\CustomerStoreFilter`) when the reminder is about neither.

Tags that a feature adds and removes (`Model\Cron\StoreTagSync`) are changed only for customers of the
store views where it is on. Customers of the others keep the tag they have, because nothing checks them.

A guest's price watch has no store view, so it follows the default store view's switch.

When all store views share the settings there is one group and no store filter, so the query is the
same as before.

Rejected:

- One query per store view, as the abandoned cart cron does: 20 store views with the same settings
  would run the same scan 20 times.
- Reading everything and checking each row's settings in PHP: the delay is part of the query, and rows
  of switched-off stores would be read again on every run.

## Consequences

- After the update a store where a feature is off stops sending, and one where only that store has it
  on starts. The age limits of each reminder keep old orders and carts out.
- Rows of a deleted store view (no store ID) are read only when all store views share the settings.
