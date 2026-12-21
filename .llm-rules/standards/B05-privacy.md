# B5. Privacy and data protection

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** any app, site or service that collects, stores or uses personal data. Personal data is any information about an identifiable person, such as a name, email address, IP address, device ID, location or payment details.
**Checked:** in the end-of-queue and pre-release standards check (A11).

**Data security and privacy are key.** This standard is a technical baseline, not legal advice. Laws change, so look up the current requirements for each region at the time rather than relying on memory (A1.4). Report anything uncertain under **Blocked on me**. The user decides all legal questions.

1. **Laws to meet:**
   - **UK:** UK GDPR, the Data Protection Act 2018, and PECR (the rules on cookies and electronic marketing), as amended, including by the Data (Use and Access) Act 2025.
   - **EU:** EU GDPR and the EU ePrivacy rules on cookies, for any users in the EU.
   - **Elsewhere:** the privacy laws of every other region the app serves (for example US state laws such as California's CCPA/CPRA, Canada's PIPEDA, Brazil's LGPD and Australia's Privacy Act).
   - Record which regions and laws apply in the project's data inventory (point 3).
   - **Where laws differ, meet the strictest one that applies.**
2. **Privacy by design and by default:**
   - collect only the data that is genuinely needed;
   - make the most private option the default setting;
   - use personal data only for the purpose it was collected for.
3. **Data inventory.** Each project keeps a data inventory in the repo (for example `docs/privacy/data-inventory.md`). For each kind of personal data, it lists: what is collected, why, the lawful basis for using it, where it's stored, who it's shared with, how long it's kept, and which regions' laws apply.
4. **Consent and cookies:**
   - non-essential cookies and tracking only start after the user opts in;
   - rejecting is as easy as accepting;
   - consent can be withdrawn at any time, as easily as it was given;
   - consent choices are recorded.
5. **Privacy notice.** Every app has a clear privacy notice or policy page, in plain English, explaining what data is used and why, people's rights, and how to make contact.
6. **People's rights.** Build in ways for people to see, export (in a machine-readable format), correct and delete their data, and to object or withdraw consent. Requests must be handled within the legal time limit (one month under UK and EU GDPR).
7. **Retention.** Every kind of personal data has a set retention period. When it ends, the data is deleted or anonymised automatically.
8. **Protecting personal data:**
   - encrypted in transit (HTTPS, B4), and sensitive data also encrypted when stored;
   - access limited to the people and systems that need it, and access to personal data logged;
   - pseudonymised (identifying details replaced with codes) where possible.
9. **Logs, errors, analytics and URLs** contain no personal data unless it's essential. Mask it where it is needed.
10. **Third parties.** List every outside service that receives personal data (hosting, email, payments, analytics, AI services). Each needs a data processing agreement. Personal data only leaves the UK/EU with a lawful transfer safeguard in place.
11. **AI services.** Never paste or upload real personal data, such as copies of a live database, into AI tools (including AI coding tools), unless it's essential and covered by the service's terms and a data processing agreement. Use made-up data instead.
12. **Higher-risk uses.** Before building anything higher-risk, ask the user, because a Data Protection Impact Assessment (DPIA) is needed first. Higher-risk includes large-scale processing, sensitive kinds of data, tracking or profiling, children's data, and automated decisions about people. If children are likely to use the service, also follow the ICO's Age Appropriate Design Code (UK) and equivalent rules elsewhere.
13. **Breaches.** Each project documents how a personal-data breach would be detected, contained and reported. Where the law requires it, the regulator (the ICO in the UK, or the relevant EU authority) must be told within 72 hours, and affected people told without undue delay if they are at high risk.
14. **Apps:** Apple apps include an accurate privacy manifest and App Store privacy details (B9). Android apps include an accurate Google Play Data safety section.
15. **Test data is always made up** (B2).
