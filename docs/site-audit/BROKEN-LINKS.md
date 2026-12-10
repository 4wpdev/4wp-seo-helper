# Pilot: Broken links

Goal: open the tab → see every broken link **matched to my posts**, fix in the editor.

```mermaid
flowchart LR
    F[Ahrefs export<br/>Links to 4xx · Links to 5xx] --> IMP[CsvImporter]
    API[Ahrefs API<br/>test queries] --> IMP2[ApiClient]
    GSC[GSC URL Inspection<br/>target URL fetch state] --> IMP3[GscProvider]
    IMP & IMP2 & IMP3 --> LINK[(link<br/>from · to · status · anchor)]
    LINK --> RES[UrlResolver<br/>from_url → post_id]
    RES --> TAB[3. Broken links tab]
    TAB --> ED[Edit post]
    TAB --> RC[Re-check URL<br/>HEAD request]
```

## Screen

```
┌ 3. Broken links ─────────────────────────────── snapshot: Ahrefs · 2026-12-10 ▾ ┐
│ 126 broken · 18 posts · new +4 · fixed −2            [Re-check all] [Export CSV] │
├─────────────────────────┬──────────────────────────┬──────┬────────┬────────────┤
│ My post (from)          │ Broken target (to)       │ Code │ Anchor │            │
├─────────────────────────┼──────────────────────────┼──────┼────────┼────────────┤
│ ▸ Post title  [Edit]    │ /old-page/               │ 404  │ "docs" │ [Re-check] │
│ ▸ Term / archive        │ https://external.tld/x   │ 410  │ "link" │ [Re-check] │
└─────────────────────────┴──────────────────────────┴──────┴────────┴────────────┘
 Filters: internal | external · 4xx | 5xx · post type · provider
```

## Steps

| # | Step | Done when |
|---|---|---|
| 1 | Schema: `snapshot`, `link` tables | tables created on activate |
| 2 | Ahrefs CsvImporter: "Links to 4xx" + "Links to 5xx" | real file imported, column map from the file |
| 3 | UrlResolver via Inventory | every `from_url` has post_id or "not a post" |
| 4 | Tab UI (WP_List_Table) | grouped by post, Edit link works |
| 5 | Re-check (HEAD) | status refreshed without new import |
| 6 | Ahrefs ApiClient | same rows via API test queries |
| 7 | GSC provider | 404 targets confirmed by URL Inspection |
| 8 | Snapshot diff | new / fixed counters |

Same pattern then repeats for **2. Meta data**.
