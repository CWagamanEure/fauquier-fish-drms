-- Whether a row in Needs review ('review') was an error or a possible duplicate before it was skipped,
-- so a skipped duplicate keeps "Import anyway".
ALTER TABLE import_rows ADD COLUMN IF NOT EXISTS review_kind ENUM('error','duplicate') NULL AFTER status;
UPDATE import_rows SET review_kind = IF(match_id IS NULL, 'error', 'duplicate') WHERE status = 'review' AND review_kind IS NULL;
