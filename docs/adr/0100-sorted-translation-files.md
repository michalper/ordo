# ADR 0100: Translation files kept sorted

## Status

Accepted.

## Context

Every PR that adds a user-facing string appends one row to the end of all 20 `i18n/*.csv`
dictionaries. Two PRs open at the same time therefore always conflict on the last lines of all
20 files. Resolving those conflicts by hand was error-prone: one resolution re-added an existing
key with a different translation, and the files ended up with mixed CRLF/LF row endings.

## Decision

- **Every dictionary is sorted by source text (byte order) and every row ends with CRLF.** A new
  string lands in its own alphabetical place, so two PRs only conflict when their strings sort
  next to each other.
- **`php Test/Tools/i18n-sort.php` sorts and normalizes all dictionaries.** A contributor can add a
  row anywhere and run it. It moves each row as its exact original bytes, so values with line
  breaks or quotes are not re-encoded.
- **`Test/Unit/I18n/TranslationCsvTest.php` fails on an unsorted file or a non-CRLF row ending**,
  next to its existing duplicate-key check.

Rejected alternative: `merge=union` in `.gitattributes`. GitHub ignores merge drivers, and a union
merge can silently keep both versions of a key - the duplicate the existing test exists to catch.

## Consequences

- The one-off sort rewrites every row's position, so this PR's diff is large. Later diffs are
  small again.
- Line breaks *inside* a quoted value are left as they are (CRLF in a few pl_PL/sl_SI rows, LF
  elsewhere). Normalizing them would change the source text those rows match.
