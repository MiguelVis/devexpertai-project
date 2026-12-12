# Domain Model

Diagrams: [entity / relationship](entity-relationship.png) (this conceptual model) and [database model](database-model.png) (the tables of `db/schema.sql`).

## Core Concepts

| Concept | Key attributes |
| --- | --- |
| User | username, password hash, first name, last names |
| Work Order | created at, creator, assignee (optional), status, location, typology L1/L2/L3, priority, description |
| Status History Entry | work order, timestamp, status, user who caused it |
| Status | code, name, is closed, sort order |
| Priority | code, name, sort order |
| Typology L1 / L2 / L3 | name, parent (L2 → L1, L3 → L2); L3 also has a default priority |
| Location | name, location type |
| Location Type | name: Habitación, Zona común, Establecimiento |

Priority values (code → name): `LOW` → Baja, `MEDIUM` → Media, `HIGH` → Alta. The code is the internal value (PHP, API, MCP); the name is UI display text only. Status values (code → name): `PENDING` → Pendiente, `ASSIGNED` → Asignado, `SOLVING` → En resolución, `SOLVED` → Resuelto, `CANCELLED` → Cancelado (closed: Resuelto, Cancelado). As with priorities, the code is the internal value and the name is UI display text only; the lifecycle below uses the names as domain language. Statuses and priorities are fixed reference data with stable ids (statuses 1–5 and priorities 1–3, in the order listed), defined by the schema rather than the seed. A work order's status and priority, a status history entry's status and an L3 typology's default priority each reference one of them.

## Relationships

- A work order has exactly one creator, zero or one assignee, one location and one L3 typology (L1 and L2 follow from it).
- A work order has one or more status history entries, ordered by time; the latest matches its current status.
- Typologies form a strict tree: each L2 has one L1 parent and each L3 has one L2 parent.
- Each location has one location type. There is one hotel, so locations have no parent.

## States and Lifecycles

```
            assign                start
Pendiente ─────────▶ Asignado ─────────▶ En resolución ─────▶ Resuelto (closed)
    ▲                   │ unassign                │
    └───────────────────┘                         │
 any non-closed status ──────────────────────────────────────▶ Cancelado (closed)
```

- **On creation:** Asignado if there is an assignee, otherwise Pendiente.
- **Assign / unassign:** setting an assignee on a Pendiente order makes it Asignado; removing the assignee from an Asignado order makes it Pendiente.
- **En resolución:** requires an assignee.
- **Resuelto:** reached from En resolución.
- **Cancelado:** reachable from any non-closed status.
- **Closed (Resuelto, Cancelado):** final; the work order can no longer be edited.
- Every status change, including the initial one, writes a status history entry.
- These transition rules are enforced by the API (PHP), not by the database; the database only guarantees that a status or priority exists.
- Priority is prefilled from the L3 typology's default priority whenever the L3 is chosen or changed. The user can override it when creating or editing.

## Important Scenarios

1. "El aire de la 214 no enfría, asígnamelo" → location 214 (type Habitación), Avería > Climatización > AC no enfría, assignee is the creator, status Asignado, priority from that L3.
2. "Gotea el grifo de la piscina, que lo mire Juan" → location Piscina, typology inferred, assignee Juan, status Asignado.
3. "Hay una bombilla fundida en el pasillo" with no matching location → location blank (prefill note in the AI Prefill log); the user picks it manually.

## Edge Cases

- **Named user is ambiguous** (two users called Juan) or doesn't exist → assignee blank (prefill note in the AI Prefill log).
- **The AI returns IDs** that don't exist, or an L3 that isn't under the returned L2/L1 → the backend blanks them (prefill note in the AI Prefill log; the UI shows no notes). The hierarchy is checked top-down: a blanked L1 or L2 also blanks the levels below it, and priority follows the L3.
- **Unassigning an En resolución order** → not allowed. An En resolución order can only be resolved or cancelled; there is no way back to Asignado (user decision 2026-12-06).
- **Editing a closed order** → rejected by the API.
