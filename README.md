<p align="center">
  <img src="public/assets/img/brand/logo-mark.png" width="120" height="114" alt="Demo Hotel">
</p>

# Hotel Maintenance PoC

A proof-of-concept web app for a hotel's maintenance staff.
A technician describes a problem in free text, **AI Prefill** drafts the work order (location, typology, priority, assignee), and the technician reviews it and saves it.
The same read-only tools that ground the AI are also available to AI assistants through an MCP server.

Stack: PHP 8 (no framework), MariaDB, HTML, W3.CSS and plain JavaScript, running locally on Windows with XAMPP. The UI is in Spanish.

![Architecture overview](docs/architecture-overview.png)

## Getting started

- [Installation and configuration](docs/install.md): from a fresh clone to a working login, plus connecting an MCP client.

## Screenshots

![Work order list (desktop)](docs/screenshots/02-work-orders-list.png)

More screens, on desktop and mobile: [screenshots gallery](docs/screenshots/README.md).

## Documentation

**Product and domain**

- [Build brief](docs/build-brief.md): goals, non-goals, MVP scope and success criteria.
- [Context](CONTEXT.md): domain vocabulary (work order, typology, location, AI Prefill...).
- [Domain model](docs/domain-model.md): entities, relationships and the status lifecycle.
- [Entity / relationship diagram](docs/entity-relationship.png): the conceptual model.
- [Database model](docs/database-model.png): the 12 tables, columns, keys and foreign keys of `db/schema.sql`.
- [Seed data](docs/seed-data.md): the sample hotel (locations, typologies, technicians).
- [Design](DESIGN.md): UI design system and screens.

**Architecture and rules**

- [Architecture](ARCHITECTURE.md): directory layout, API, frontend, MCP server, LLM providers, testing.
- Diagrams: [overview](docs/architecture-overview.png) and [detailed](docs/architecture.png).
- [Constraints](CONSTRAINTS.md): the MUST / MUST NOT rules every change respects.
- [Technical discovery](docs/technical-discovery.md): technical choices and their reasons.
- [Architecture decision records](docs/adr/): the PHP backend runs the agent loop (0001); read-only tools shared with MCP (0002).
- [Feature specs](docs/specs/): one implementation spec per feature.
- [OpenAPI description](docs/openapi.json): the JSON API (derived from the endpoint specs; not served).

**AI Prefill quality**

- [Evaluation guide](docs/evaluation/README.md): how AI Prefill accuracy is measured, run and read.
- [Evaluation reports](docs/evaluation/): results per provider.
- [Risks and open questions](docs/risks-and-open-questions.md).

**Development process**

- [Agent instructions](AGENTS.md): startup workflow and working rules for coding agents.
- [Progress](PROGRESS.md): verified state and session log.
- [Feature list](feature_list.json): every feature and its status.
- `./init.sh`: the verification gate (syntax check and full test suite).
