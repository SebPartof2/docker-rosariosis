# Teacher MCP

Connects Claude to RosarioSIS as a teacher. The connection is a remote MCP
server with OAuth, added in Claude as a custom connector. Claude can view
anything the teacher sees in Next. If the connector allows it, Claude can also
take attendance and change grades.

You make connectors in Next, on the **Claude Connectors** page (`/next/#/connectors`):

- A teacher makes connectors that act for themselves.
- An administrator makes connectors that act for one or more teachers. Each tool
  call names the teacher (`teacher_id`).
- Each connector has a name, its teachers and two permissions: *Take attendance*,
  and *Enter grades* (grades, assignments, categories, final grades). Viewing is
  always allowed.
- Making a connector shows an OAuth client ID and secret. The secret is shown
  once; *New secret* replaces it.
- *Sign Claude out* deletes Claude's tokens. *Delete* removes the connector.
- A change to a connector's teachers or permissions applies to Claude at once.

## Setup

1. Activate **Teacher MCP** and **Next** in *School > Configuration > Plugins*.
   The tables are created on activation, or on first use.
2. The Docker image serves the OAuth discovery URLs at the site root
   (`conf/apache-teacher-mcp.conf`, `/.well-known/oauth-*`). On another server,
   map them to `plugins/Teacher_MCP/well-known.php` the same way.
3. Serve RosarioSIS over HTTPS: Claude refuses plain HTTP. Behind a proxy that
   ends TLS (Dokploy, Traefik), `X-Forwarded-Proto` gives the scheme. To force
   the public address, set `TEACHER_MCP_BASE_URL` (environment variable, or a
   constant in `config.inc.php`), for example `https://sis.example.com`.

## Connect Claude

1. In Next, open **Claude Connectors** and click **New connector**.
2. In Claude, go to **Settings > Connectors > Add custom connector**. Paste the
   server URL (`https://<host>/plugins/Teacher_MCP/mcp.php`). Under **Advanced
   settings**, paste the client ID and client secret.
3. Click **Connect**. RosarioSIS opens. Sign in as the connector's owner and
   click **Allow**.

If you were already signed in, the approval page reloads itself once first.
The RosarioSIS cookie is `SameSite=Strict`, so the browser does not send it on
the jump from claude.ai. A same-site reload does carry it. If you are not
signed in, Next asks you to, then returns to the approval page.

## Tools

Every tool except `list_teachers` takes `teacher_id`. It is required when the
connector has more than one teacher, and optional when it has one.

| Tool | What it does | Permission |
| --- | --- | --- |
| `list_teachers` | Teachers of the connection, what Claude may change, today's date | |
| `get_teaching_center` | Sections meeting on a date, attendance taken, assignments to score | |
| `list_sections` | All of the teacher's sections this quarter | |
| `get_roster` | Students in a section | |
| `get_student` | Student card: schedule, contacts, grades in all courses | |
| `get_attendance` | A section's attendance on a date, with the attendance codes | |
| `get_gradebook` | Categories, assignments, points and totals | |
| `get_assignment` | One assignment | |
| `get_final_grades` | Grade scale and posted final grades | |
| `take_attendance` | Save attendance | Take attendance |
| `enter_grades` | Points and comments | Enter grades |
| `save_assignment`, `delete_assignment` | Add, edit, delete assignments | Enter grades |
| `save_category`, `delete_category`, `set_category_weighting` | Grade book categories and weighting | Enter grades |
| `post_final_grades` | Post final grades in the posting window | Enter grades |

Tools call the Next API functions (`plugins/Next/includes`) as the teacher. The
rules are therefore those of Next and the classic programs: the teacher's
profile permissions, edit and posting windows, rosters, grade scales and hooks.
Next errors come back to Claude as tool errors (`NextApiError`, thrown when
`$next_api_throw` is set).

## Security

- OAuth 2.1, authorization code with PKCE (S256). Codes last 10 minutes and are
  used once. Access tokens last 1 hour and refresh tokens 30 days. Refresh tokens
  are used once, then replaced. Only SHA-256 hashes of secrets and tokens are
  stored (`teacher_mcp_connectors`, `teacher_mcp_tokens`).
- Claude does not register clients (no dynamic client registration). The client
  ID and secret come from Next.
- Allowed redirect URIs are Claude's callbacks
  (`https://claude.ai/api/mcp/auth_callback`, `https://claude.com/...`) and
  loopback addresses (Claude Code, Claude Desktop).
- Only the connector's owner can approve it. Checked again on every call: the
  owner is still an administrator (or the same teacher), the teachers are still
  teachers, and the school year has not changed. After rollover, connectors stop
  working; make new ones.
- `mcp.php` and `token.php` run without a RosarioSIS cookie, on a session that
  is never saved. Each request acts as one teacher.
- Every tool call is written to the PHP error log (`docker logs`), with the
  connector, the teacher and the arguments.
- Student information Claude reads is sent to Anthropic. Check your school's
  rules before connecting.

## Files

- `mcp.php`: MCP endpoint (Streamable HTTP, stateless, JSON responses; protocol
  2025-11-25, 2025-06-18, 2025-03-26).
- `authorize.php`, `token.php`, `well-known.php`: OAuth.
- `api.php`: Next's Claude Connectors page.
- `includes/Common.fnc.php`: boot, URLs, connectors, tokens.
- `includes/Protocol.fnc.php`, `includes/Tools.fnc.php`: MCP messages and tools.
- `install.sql`: tables (PostgreSQL).

The older `MCP_Server` plugin is a separate read-only server that uses bearer
tokens made by administrators.
