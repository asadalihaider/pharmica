# Engineering process (ENG)

- **ENG-1 Rules registry:** the rules live in the repository with their tests; CI fails if a rule has no test. This doc is regenerated from the registry once the repository exists.
- **ENG-2 Accountant sign-off:** worked examples for weighted average cost (including zero and negative stock), quick-receive true-ups, purchase returns, the two tax profiles, progressive onboarding and the sub-ledger reports; disputed treatments go on an unresolved list. The R3 posting map is signed off before R3.
- **ENG-3 Counter speed:** a five-item sale from first scan to printed receipt in under 20 seconds at p95 over 200 timed runs, online and offline, on the minimum supported PC.
- **ENG-4 Capacity:** a load test at twice the peak measured in discovery, with pass/fail limits written down first.
- **ENG-5 Migrations:** server migrations are versioned and checksummed, forward-repair only, with a restore test before any schema change in production; shell migrations follow SYN-9.
