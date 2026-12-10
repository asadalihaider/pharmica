# Sub-ledgers and accounting (ACC)

- **ACC-1 Sub-ledgers in the same transaction:** each document updates stock, khata, distributor, cash and tender sub-ledgers in the same transaction. Documents are never edited; corrections are new documents. Each record carries tenant, legal entity and branch.
- **ACC-2 Nightly reconciliation:** a nightly job checks stock value against movements, khata and distributor balances against their documents, and cash and tenders against closings, and shows differences on a screen.
- **ACC-3 Tax profiles:** the default profile is "unregistered retailer": bills show no output tax line and purchase tax goes into cost. A "registered" profile records output and input tax. Each line keeps a snapshot of its tax treatment; changing settings never changes posted lines.
- **ACC-4 Tenders, pay-outs and rounding:** each sale records its tenders (cash, card, JazzCash, Easypaisa, Raast, or a split), with a reference for non-cash payments; non-cash tenders can be recorded offline. Pay-outs from the till are documents. Cash rounding is recorded per bill. Settlement of provider payments comes later.
- **ACC-5 Dates:** each document keeps its occurrence time, business date and posting time; daily reports close by business date, and late documents are marked rather than changing closed days.
- **ACC-6 Journal later:** the double-entry journal and accounting screens come in R3, mapped from the stored posting facts (STK-3) and documents; the accountant signs off the posting map before R3 starts.
