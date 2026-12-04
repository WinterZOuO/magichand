# Objects (Phase 1)

Database access objects for the `mh_*` tables, following the AVideo convention
(`plugin/<Name>/Objects/*.php`, classes extending `ObjectYPT`, parameterised queries through
`sqlDAL`). Every financial write must happen inside a DB transaction and create an immutable
ledger row. Namespace: `MagicBusiness\Objects`. Empty in Phase 0.
