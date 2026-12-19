- Campaigns started by another campaign's action (for example a "tag added" campaign reacting to
  an "add tag" action) now run right away. Before, on a queue consumer that stays running, they
  waited until the consumer process stopped, and were lost if it was stopped or crashed.
