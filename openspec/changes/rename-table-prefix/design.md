# Design

## Decisions

### 1. Edit the old migrations and add one that renames

If a new install created `billing_*` and renamed it afterwards, it would still clash with an app's own tables. So the first migration now creates `tally_*`. An existing install has already run it, and gets the new names from a new migration.

The later migrations that alter the payments table can run on either name: an app coming from v0.2.0 runs `2026_11_16_000001` *before* the rename. They look for the package's own column on `tally_payments` and otherwise use `billing_payments`.

### 2. The rename checks before it changes anything

- All nine `tally_*` tables exist: this is a new install, nothing to rename. Any `billing_*` table then belongs to the app and is left alone.
- Otherwise, each table is renamed. If a `billing_*` table and its `tally_*` name both exist, the migration stops with an error before the first rename.
- MySQL cannot undo a table rename in a transaction. If the migration is interrupted, running it again finishes the work.

### 3. Index and foreign key names follow

Laravel finds an index or a foreign key by a name built from the table name. A rename keeps the old names, while a new install gets new ones, so a later migration would work on one and fail on the other. The migration renames them too.

MySQL cannot rename a foreign key. The new key is added before the old one is dropped, so the link is enforced throughout. MySQL checks every row when it adds a key, so a very large table takes longer.

### 4. Going back

Rolling back always restores `billing_*`, the names the previous version of the code needs. It stops with an error if the app has a table with one of those names.

## Risks

- **Raw queries in host apps break.** → Listed first in the changelog, with the full list of tables.
- **Apps that published the migrations** have their own copies of the old ones. These still work: they create `billing_*`, and the new migration renames it. → The upgrade note tells them to publish again.
