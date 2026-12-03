# Pre-Implementation Deliverable Sequence

- **Version:** 0.1 (provisional)

Each gate requires the owner's explicit approval. No source code is written before Gate 6.

| Step | Deliverable | Depends on | Gate |
|---|---|---|---|
| 1 | Reference analysis v0.1 (search-based) → v1.0 after direct-access verification | Network access or pasted content | — |
| 2 | Question Groups 1–3 answered; decision register updated | Owner answers | G1: discovery complete |
| 3 | Advanced-capability evaluation (value, complexity, risk, v1 or later) and recommended scope | D-01–D-09 | G2: scope approved |
| 4 | PRD: FR/NFR IDs, user stories, business rules, sync rules, traceability matrix, success metrics | G2 | G3: PRD approved |
| 5 | Inventory synchronization rules specification (every scenario × 12 attributes) | G3 | Reviewed with the PRD |
| 6 | Screen inventory, user journeys, design system, then clickable HTML/CSS mockups for every approved screen and state | G3, D-16/D-17 | G4: design approved |
| 7 | Technical architecture set (24 documents in brief §8), including the data model, queue design, threat model and error-code catalog | G3 (in parallel with step 6 where independent) | G5: architecture approved |
| 8 | Test strategy and test-case catalog; performance targets based on D-09 | G3, step 7 | Reviewed with G5 |
| 9 | Development roadmap (phases 4–10 with effort ranges and assumptions) | Steps 6–8 | — |
| 10 | Final review package and implementation-readiness checklist | All of the above | **G6: implementation authorized** |
