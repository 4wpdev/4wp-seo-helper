# Providers — 0. Settings

```
┌ 0. Settings ───────────────────────────────────────────────────────┐
│ Provider       Mode               Status          Last snapshot     │
├────────────────────────────────────────────────────────────────────┤
│ Ahrefs         (•) Manual ( ) API  ● active        2026-12-10        │
│                [Upload CSV / ZIP]   API key [••••]  [Test]           │
│ Google GSC     API (existing Gsc)   ● active        —                │
│ Semrush        Manual · API         ○ coming soon                    │
│ Serpstat       Manual · API         ○ coming soon                    │
│ SE Ranking     Manual · API         ○ coming soon                    │
└────────────────────────────────────────────────────────────────────┘
```

| Provider | Manual (file) | API | Status |
|---|---|---|---|
| **Ahrefs** | ✅ Bulk export CSV / "All issues" ZIP | ✅ API v3: test queries now, paid plan later | **in work** |
| **Google Search Console** | — | ✅ reuses `includes/Gsc/Client` (URL Inspection, Search Analytics) | **in work** |
| Semrush | placeholder | placeholder | coming soon |
| Serpstat | placeholder | placeholder | coming soon |
| SE Ranking | placeholder | placeholder | coming soon |

## Contract

```php
interface ProviderInterface {
    public function id(): string;            // 'ahrefs', 'gsc', 'semrush' …
    public function label(): string;
    public function modes(): array;          // ['manual', 'api']
    public function is_available(): bool;    // placeholders → false
    public function import( Snapshot $snapshot, array $input ): ImportResult;
}
```

New provider = one folder in `Providers/` + one `issue-map.json`. Nothing else changes.

## Open points

- Ahrefs API: what the free test queries allow (targets, endpoints) — check in docs.ahrefs.com before step 6.
- Ahrefs CSV columns/encoding — take from a real export, not assumed.
- GSC has no site crawl: it confirms/enriches URLs, it does not find broken links itself.
