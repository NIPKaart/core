---
status: accepted
date: 2026-09-26
---

# Preserve source records, provenance and history

Imported parking records remain attributable to their source dataset and external source identity. Core preserves enough import and publication history to explain what a source supplied, when NIPKaart received it, what changed and which delivery produced the public representation.

A source record disappearing from one complete delivery is evidence that it is missing from that delivery, not proof that the physical parking place no longer exists. The municipal exception below applies only to current location rows.

## Municipal exception ([#1623](https://github.com/NIPKaart/core/issues/1623))

A public marker needs current source support. At publication of a complete, timely municipal selection, hide newly absent locations and record the first absence. Restore a matching location with its original UUID before evaluating removals. Explicit visibility decisions take precedence.

After 90 days of continuous absence, a further qualifying publication may remove the unreferenced location row. Keep local corrections, protected references, import snapshots and publication history. A later return after deletion gets a new UUID. Other source types keep their existing policies.

## Consequences

- Identity for imported records is source-qualified, such as `(dataset_source, external_id)`.
- Core retains source records/imports and publication provenance instead of replacing them with an untraceable normalized row.
- Missing-state tracking may include `last_seen_at`, `missing_since` and consecutive successful missing deliveries.
- Other automatic deactivation policies require a separate decision.
- If the same source identity returns while the location is retained, reactivate/reconcile the existing record rather than manufacturing a new identity.
- Sanity checks may block implausible bulk or geometry changes from publication without discarding the received delivery.

## References

- [European data foundation](../product/data-foundation.md)
- [Trust, provenance and freshness](../product/trust-and-provenance.md)
