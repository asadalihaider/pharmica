# Decisions (frozen)

Do not change without the founder's approval and a new fact.


These decisions are settled. Reopen one only with a new fact (usually from discovery).

| # | Decision | Why | New fact that would reopen it |
|---|---|---|---|
| D1 | POS runs in a thin desktop shell (Tauri) around the React POS, on Windows 10 or later counter PCs; phones are for the back office and owner dashboard only | Durable local storage, silent printing, cash drawer; counters keep selling through internet and server outages | More than about 30% of surveyed counter PCs run Windows 7 |
| D2 | Offline-first with two-stage ingest: the server first stores each signed bill in an append-only inbox and acknowledges it, then posts it; a valid signed sale is always posted, possibly with flags | A sale that happened is never rejected, and one bad document never blocks the rest | — |
| D3 | One app server and one database server, with asynchronous WAL archiving to a second location and nightly dumps; no synchronous replication and no warm standby in R1 | Synchronous replication adds an everyday failure mode to guard a rare one; devices hold signed acknowledgements to restore what a server loss drops | Losing two minutes of back-office entries proves unacceptable to stores |
| D4 | Moving weighted average cost per product and branch; batch tracked from scans and open packs, strictly for controlled products | Loose strips carry no batch code; weighted average is allowed under IAS 2 (accountant to confirm) | The accountant rejects weighted average |
| D5 | No QP duty tracking in R1: controlled entries record who dispensed, as a paper register does, and nothing flags or reports QP presence | Tracking creates records about the store that others may demand, and its passkey and re-verification build is large for a legally gated feature | Legal advice confirms duty records are safe to hold and stores ask for them |
| D6 | Medicine classification verified per medicine concept by a contracted pharmacist; products link to a concept; unlinked products sell with a flag | One verification covers every brand; sales are never blocked by catalog work | No pharmacist can be contracted |
| D7 | Controlled (Schedule B/D) sales can be captured offline as full provisional register entries; register numbers are assigned at sync; the paper register remains the store's legal record | The electronic number has no legal weight in R1, so forcing an online number only pushed stores onto paper during outages | The authority accepts an electronic register, so numbers gain legal weight |
| D8 | One legal entity and one branch per pilot store; the schema carries `legal_entity_id` and `branch_id` from day one | Keeps multi-entity chains and transfers possible later without building them now | Most pilot stores run two or more counters, which needs shared local state |
| D9 | R1 keeps sub-ledgers (stock, khata, distributor, cash and tenders) reconciled nightly; the double-entry journal comes with R3's accounting screens and is generated from the immutable documents | No one reads a journal until R3; the documents allow posting history later | — |
| D10 | Default tax profile is "unregistered retailer": no output tax on bills, purchase tax goes into cost; a registered profile adds output and input tax | Most target stores are not registered for sales tax, and MRPs are tax-inclusive | A meaningful share of stores are registered for sales tax |
| D11 | Stack: Laravel 13 on PHP 8.5, PostgreSQL 18.7, Redis + Horizon, Filament back office, React + TypeScript POS inside Tauri | Founder's strengths; boring, proven parts | — |
| D12 | Pilot price PKR 1,000 per branch per month, free setup; non-pilot price includes the contracted pharmacist and support | Pilots prove value; real pricing set after pilots | — |
| D13 | Tax planning for Netrex: PRA rate 0%, 5% or 16%, pending written advice | Classification of the service is not yet confirmed | — |
