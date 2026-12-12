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

Desktop and mobile views of each screen (seeded demo data). Click a thumbnail to open it full size.

| Screen | Desktop | Mobile |
| --- | --- | --- |
| Login | <a href="docs/screenshots/00-login.png"><img src="docs/screenshots/00-login.png" width="320" alt="Login, desktop"></a> | <a href="docs/screenshots/m00-login.png"><img src="docs/screenshots/m00-login.png" width="120" alt="Login, mobile"></a> |
| Dashboard | <a href="docs/screenshots/01-dashboard.png"><img src="docs/screenshots/01-dashboard.png" width="320" alt="Dashboard, desktop"></a> | <a href="docs/screenshots/m01-dashboard.png"><img src="docs/screenshots/m01-dashboard.png" width="120" alt="Dashboard, mobile"></a> |
| Work order list | <a href="docs/screenshots/02-work-orders-list.png"><img src="docs/screenshots/02-work-orders-list.png" width="320" alt="Work order list, desktop"></a> | <a href="docs/screenshots/m02-work-order-list.png"><img src="docs/screenshots/m02-work-order-list.png" width="120" alt="Work order list, mobile"></a> |
| New work order (manual) | <a href="docs/screenshots/03-new-work-order-manual.png"><img src="docs/screenshots/03-new-work-order-manual.png" width="320" alt="New work order form, desktop"></a> | <a href="docs/screenshots/m03-new-work-order-manual.png"><img src="docs/screenshots/m03-new-work-order-manual.png" width="120" alt="New work order form, mobile"></a> |
| New work order with AI: description | <a href="docs/screenshots/04-new-order-with-ai-inference.png"><img src="docs/screenshots/04-new-order-with-ai-inference.png" width="320" alt="AI Prefill dialog, desktop"></a> | <a href="docs/screenshots/m04-new-order-with-ai-inference.png"><img src="docs/screenshots/m04-new-order-with-ai-inference.png" width="120" alt="AI Prefill dialog, mobile"></a> |
| New work order with AI: prefilled form | <a href="docs/screenshots/05-new-order-with-ai-prefill.png"><img src="docs/screenshots/05-new-order-with-ai-prefill.png" width="320" alt="Form prefilled by AI, desktop"></a> | <a href="docs/screenshots/m05-new-order-with-ai-prefill.png"><img src="docs/screenshots/m05-new-order-with-ai-prefill.png" width="120" alt="Form prefilled by AI, mobile"></a> |
| Work order detail | <a href="docs/screenshots/06-order-details.png"><img src="docs/screenshots/06-order-details.png" width="320" alt="Work order detail, desktop"></a> | <a href="docs/screenshots/m06-order-details.png"><img src="docs/screenshots/m06-order-details.png" width="120" alt="Work order detail, mobile"></a> |
| Edit work order | <a href="docs/screenshots/07-work-order-edit.png"><img src="docs/screenshots/07-work-order-edit.png" width="320" alt="Edit work order, desktop"></a> | <a href="docs/screenshots/m07-work-order-edit.png"><img src="docs/screenshots/m07-work-order-edit.png" width="120" alt="Edit work order, mobile"></a> |
| Status history | <a href="docs/screenshots/08-work-order-history.png"><img src="docs/screenshots/08-work-order-history.png" width="320" alt="Status history, desktop"></a> | <a href="docs/screenshots/m08-work-order-history.png"><img src="docs/screenshots/m08-work-order-history.png" width="120" alt="Status history, mobile"></a> |
| Side menu | | <a href="docs/screenshots/m09-sidebar.png"><img src="docs/screenshots/m09-sidebar.png" width="120" alt="Side menu, mobile"></a> |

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
