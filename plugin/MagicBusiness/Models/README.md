# Models (Phase 1)

Domain models of the MagicHand business layer (orders, entitlements, ledger entries,
commission rules ...). Keep them free of AVideo dependencies where practical so they can
be unit-tested without a running AVideo. Namespace: `MagicBusiness\Models`, autoloaded by
`Services/bootstrap.php`. Empty in Phase 0.
