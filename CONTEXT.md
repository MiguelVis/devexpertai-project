# Context

Shared vocabulary for the hotel maintenance app. Documents are in English; UI labels and stored domain values are in Spanish (shown in parentheses).

## Glossary

### Work Order (Parte de trabajo)
A request to fix or check something in the hotel. Has a creator, an optional assignee, a status, a location, a three-level typology, a priority and the full free-text description written by the user. Code and API use `work-order`.

### Description
The complete free text the user wrote to report the problem. Stored verbatim; it is also the input for AI Prefill.

### Creator
The authenticated user who saved the work order. Set by the system, never inferred.

### Assignee
The user responsible for resolving a work order. Optional. Set manually or by AI Prefill when the description names a user or the creator self-assigns ("asígnamelo").

### Status
Lifecycle position of a work order: Pendiente, Asignado, En resolución, Resuelto, Cancelado. Resuelto and Cancelado are **closed** statuses. Each status has a stable **code**, used by code, the API and the MCP, and its Spanish **name**, shown only in the UI: `PENDING` → Pendiente, `ASSIGNED` → Asignado, `SOLVING` → En resolución, `SOLVED` → Resuelto, `CANCELLED` → Cancelado. Code never compares or stores status names. Docs keep using the Spanish names as domain language.

### Status History Entry
An immutable record of a status change: timestamp, new status, and the user who caused it.

### Typology (Tipología)
Three-level classification of a work order. Level 1 is the kind of request (e.g. Avería), Level 2 the system or area (e.g. Climatización), Level 3 the specific problem (e.g. AC no enfría). Each level belongs to exactly one parent in the level above.

### Default Priority
The priority attached to a Level 3 typology. A work order's priority is prefilled from its Level 3 typology; the user can change it.

### Priority
How urgent a work order is. Each priority has a stable **code**, used by code, the API and the MCP, and a Spanish **name**, shown only in the UI: `LOW` → Baja, `MEDIUM` → Media, `HIGH` → Alta. Code never compares or stores priority names.

### Location (Localización)
A place in the hotel where work is needed, e.g. "214" (a room: rooms are named by their number only, with type Habitación), "Piscina". Locations form a flat list, each with one Location Type.

### Location Type
Category of a location: Habitación, Zona común, Establecimiento (the hotel as a whole).

### User
A person who logs in with username and password. All users have the same permissions in the proof of concept.

### AI Prefill (Prerellenado por IA)
Turning a description into suggested values for location, typology L1/L2/L3 and assignee, shown in the creation form for the user to review before saving. Called "inference" in the API (`get-work-order-inference`).

### Prefill Note
A short reason recorded in the AI Prefill log when the backend leaves a field blank because the AI could not match it confidently (e.g. "Habitación 999 no encontrada"). It is not shown to the user: the field is simply empty in the form.

### MCP Server
The project's own stdio Model Context Protocol server. It exposes the read tools to MCP clients such as Claude Code and Claude Desktop. The app does not go through it: AI Prefill calls the read tools in-process.

### Read Tool
A read-only function an LLM can call for hotel data: locations, location types, typologies, assignable users and work orders. AI Prefill calls the catalog read tools in-process; the MCP server exposes all of them; the work-order tools and `list_location_types` are for MCP clients only. No read tool creates, modifies or deletes anything.

### LLM Provider
A configured external model endpoint (base URL, API key, model) that speaks the Anthropic Messages format, e.g. Anthropic API (Claude) or DevExpert inference.

## Rejected / Ambiguous Terms

### Task / Tarea / Orden de trabajo
Use `Work Order` (Parte de trabajo). All three were used for the same concept.

### Inference (as a user-facing term)
Use `AI Prefill` in product language. "Inference" stays only in the endpoint name.

### Claude Code (as a model)
Claude Code is an agent CLI, not a model. Use `Claude models via the Anthropic API`. Claude Code is not part of the runtime.

### Closed
Means Resuelto or Cancelado only, never "not visible" or "archived".
