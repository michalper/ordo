# ADR 0169: The latest survey answer of a customer is kept

## Status

Accepted.

## Context

A prompt and its answer are one row in `ordo_survey_prompt`. The daily cleanup treated that table as a
short queue and deleted every answer after 24 hours. Segments, campaign conditions and Customer 360 read
answers from the same row, so a customer who answered yesterday looked like one who was never asked.

## Decision

The cleanup keeps, for each customer and question, the latest answer. It still deletes older answers to
the same question, anonymous answers, which nothing reads, and prompts without an answer.

## Alternatives considered

- **Copy answers to a table of their own**: a second place to export, erase and keep in step, for the
  same data.
- **Keep every answer**: the table would grow without limit.

## Consequences

- The table grows with the number of customers times the questions they answered, not with time.
- Kept answers are erased with the customer, and exported in the personal data export, as before.
- Answers already deleted cannot be restored.
