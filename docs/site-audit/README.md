# Site Audit — architecture

Multi-vendor module: SEO data from any provider → one normalized model → one screen.
The SEO specialist does not care where the data came from (file or API).

| File | What |
|---|---|
| [PARAMETERS.md](PARAMETERS.md) | Universal list of audit criteria (Ahrefs as baseline) |
| [BROKEN-LINKS.md](BROKEN-LINKS.md) | Pilot: Broken links |
| [PROVIDERS.md](PROVIDERS.md) | Providers: Ahrefs (Manual / API), GSC, placeholders |

## Menu

```
SEO Helper
└── Site Audit
    ├── 0. Settings        providers: Ahrefs (Manual | API) · GSC · Semrush · Serpstat · SE Ranking
    ├── 1. Overview        health score, issues by severity, trend vs previous snapshot
    ├── 2. Meta data       title / description / H1 / canonical / OG — missing or broken
    ├── 3. Broken links    4xx/5xx targets ↔ my posts (pilot)
    └── 4. *               indexability, redirects, performance, duplicates, images, hreflang …
```

## Data flow

```mermaid
flowchart LR
    subgraph P[0. Providers]
        A1[Ahrefs · CSV/ZIP]
        A2[Ahrefs · API]
        G[GSC · API<br/>existing Gsc module]
        X[Semrush / Serpstat / SE Ranking<br/>placeholders]
    end

    subgraph N[Normalize]
        R[Provider adapter<br/>raw → common fields]
        M[Issue map<br/>vendor issue → our code]
    end

    subgraph S[Storage]
        SN[(snapshot)]
        U[(url)]
        I[(issue)]
        L[(link)]
    end

    subgraph V[Site Audit screens]
        O[1. Overview]
        MD[2. Meta data]
        BL[3. Broken links]
        E[4. *]
    end

    A1 & A2 & G & X --> R --> M --> SN
    SN --> U & I & L
    U -- url → post_id --> INV[Inventory]
    I & L --> O & MD & BL & E
    INV --> BL & MD
```

## Code layout (as built)

```
includes/SiteAudit/
├── Module.php              bootstrap, schema upgrade, WP-CLI
├── Schema.php              4 tables: forwp_audit_snapshots · _urls · _issues · _links
├── Repository.php          batched inserts, stats, diffs
├── CsvReader.php           UTF-8 / UTF-16 BOM, tab · comma · semicolon, header detection
├── IssueCatalog.php        groups + keyword mapping of vendor issue names
├── UrlResolver.php         url → post / term (export host = this site)
├── Checker.php             live HEAD/GET re-check
├── Settings.php            providers on/off + mode, Ahrefs key
├── Cli.php                 wp forwp-seo audit import <file> --kind=links|urls|issues
└── Providers/
    ├── ProviderInterface.php · Registry.php · Placeholder.php
    ├── Ahrefs/Provider.php     manual import: links CSV · Internal URLs CSV · All issues ZIP
    ├── Ahrefs/ApiClient.php    GET api.ahrefs.com/v3/site-audit/projects (connection test)
    └── Gsc/Provider.php        URL Inspection via existing Gsc connection

includes/Admin/SiteAuditPage.php   tabs 0–4 · assets/css/admin-site-audit.css
```

## Storage

```mermaid
erDiagram
    SNAPSHOT ||--o{ URL : has
    SNAPSHOT ||--o{ ISSUE : has
    SNAPSHOT ||--o{ LINK : has
    SNAPSHOT { id provider mode created_at status }
    URL { id snapshot_id url http_status indexable canonical title description h1 post_id }
    ISSUE { id snapshot_id url issue_code severity raw_code source }
    LINK { id snapshot_id from_url to_url to_status anchor follow from_post_id }
```

- One snapshot = one import (file or API run). Diff of two snapshots = new / fixed.
- `raw_code` keeps the vendor issue when the map has no match: nothing is lost.
- Merge rule: per URL, latest snapshot per provider; screens show which provider reported it.
