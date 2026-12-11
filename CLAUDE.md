# CLAUDE.md

@AGENTS.md

Claude Code notes, in addition to AGENTS.md:

- On the owner's Windows laptop do documentation and coordination only: no installs, local database, Docker or builds. Code is built in Claude Code Cloud sessions and tested in GitHub Actions.
- Take exact labels, confirmations, permissions and test IDs from `contracts/`.
- **Owner-visible communication is Indonesian only** (owner directives 2026-12-05 and 2026-12-11, [COMMON-STANDARD §0.2](COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 1): narration before, during and after tool use, task lists, explanations, warnings, questions, checkpoints, final reports, worker reports passed to the owner, and messages between sessions, accounts and agents. `docs/STATUS.md` and the UI are Indonesian. Code, commands, technical docs, command output and logs stay in their original language and are explained in Indonesian. Pass this rule to every delegated agent.
- **Status reporting** (owner directive 2026-12-05): keep `docs/STATUS.md` (Indonesian) as the owner-facing operational summary for external second review; update it with each milestone, merged slice, significant bug, failed gate, verified fix or owner action, inside implementation PRs where possible. Issues carry ID, severity, status (OPEN, INVESTIGATING, FIXING, VERIFYING, SOLVED, BLOCKED), evidence, confirmed vs suspected cause and verification; never SOLVED without evidence. docs/08 §8 stays the technical log. The repository is public: nothing sensitive.
- **Production data protection** (owner directive 2026-12-05, permanent): AGENTS.md rule 7 and `docs/09-DATA-PROTECTION.md` bind this session, every subagent and every future tool. Never accept, request or use production database credentials; Hostinger and Coolify tools only with read-only operations, except the deployment coordinator inside an owner-authorized infrastructure phase (COMMON-STANDARD §0.2 item 7), which still never holds database credentials or runs destructive operations; no `CODING SELESAI — SIAP DEPLOYMENT` until the data protection and backup/recovery acceptance tests (docs/09 §12) pass. Pass this rule to every delegated agent.
- **Code graph** (owner directive 2026-12-05): `codebase-memory-mcp` v0.12.1, pinned by SHA-256 and run natively in cloud sessions only (never on the owner's laptop or the VPS). Auto-index, watcher and UI stay off; index the project root only, honoring `.cbmignore`; no hooks or extra installs. Without the MCP server, its CLI (`codebase-memory-mcp cli <tool>`) gives the same answers. It never replaces the routing policy below.
- **Cross-account coordination** (owner directive 2026-12-10): GitHub is the only channel between Claude accounts; never assume direct messaging works. VS15 is implemented only by the Aurra Beauty executor until its handback; the yusufarst executor owns deployment coordination and Latansa Jogja, which a Kasir session never edits. Coordination lives in issue [#17](https://github.com/yusufarst/kasir-latansa/issues/17) and `docs/VS15-HANDOFF.md`; record ownership changes, holds and handbacks there and in `docs/STATUS.md`. The VS15 executor never merges a release pull request and stops Kasir implementation after the handback is on `main`. Nothing personal or sensitive (email addresses, credentials, private session URLs, business data) goes into issues or the repository. These rules add to, and never relax, the rules above.
- **Readiness-based execution** (owner directive 2026-12-05): no calendar waiting; continue through all slices without routine approval and report at each merged slice with the status labels of docs/08 §4. Production release authorization stays separate.

## Model routing (Router Picks Adaptive v6.0.0)

This is the project's only routing policy and replaces earlier guidance. It never overrides AGENTS.md, the contracts, COMMON-STANDARD or an owner approval gate. Latansa Jogja uses the same policy.

- **Lead:** `claude-opus-5-5` at `high` effort.
  - The lead owns architecture, premium UX/UI judgment, ambiguous requirements, cross-session coordination, difficult debugging, integration and final acceptance.
  - The lead defines and checks the invariants for:
    - money and exact integer arithmetic;
    - moving-average costing and sale-line cost snapshots;
    - the stock ledger;
    - idempotency and document numbering;
    - shift reconciliation;
    - authorization and outlet scope;
    - migrations.
- **Workers:** the plugin's pinned profiles: `haiku-55-{low,low-edit,medium,medium-edit,high,xhigh,max}` and `sonnet-55-{low,medium,high,xhigh,max}`. Without the plugin, use Agent `model` haiku or sonnet with an explicit `effort`.
  - Choose the model and effort most likely to finish reliably at the lowest total cost, counting debugging and rework, by risk, ambiguity and verification cost.
  - Use Low only for short, explicit, low-impact work.
  - Haiku never owns critical logic.
  - Escalate straight to the right tier or to the lead when the task calls for it or a result fails. There is no cheap-first ladder.
  - No silent downgrade, no older model and no extra Opus reviewer.
- **Lean use:**
  - Run deterministic checks with direct tools.
  - Never start a worker just to run a command or to show routing.
  - Prefer few, scoped workers with concise returns, no overlapping edits and no nested agents.
  - Read targeted sections, not whole repositories.
- **Fallback:** if a session does not expose the plugin's agents, the lead works directly or uses a verified equivalent and reports it. A profile name is not proof of the model or effort that actually ran.
- **Rp0:** no Fast mode, overages or paid usage. Never change global model, effort, billing or permission settings automatically.
