-- ============================================================
-- Threads API support — schema migration
-- Adds 'threads' to the platform ENUM. Run once after upgrading.
--
-- Idempotent: safe to re-run.
-- ============================================================

-- Extend the platform ENUM to include 'threads'.
-- MySQL re-validates existing rows on ALTER, but since we're only
-- adding a value (not removing), this is a metadata-only change
-- and runs near-instantly even on big tables.
ALTER TABLE accounts
    MODIFY platform ENUM('facebook', 'instagram', 'threads') NOT NULL;
