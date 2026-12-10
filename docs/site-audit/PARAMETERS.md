# Universal audit criteria

Baseline = Ahrefs Site Audit report groups (Reports sidebar + Bulk export).
Our code is provider-neutral; each provider maps into it.

```mermaid
flowchart TB
    SA((Site Audit))
    SA --> H[HTTP status<br/>2xx · 3xx · 4xx · 5xx · no response]
    SA --> LK[Links<br/>broken · to redirect · nofollow · mixed content · orphan]
    SA --> MT[Meta data<br/>title · description · H1 · canonical]
    SA --> IX[Indexability<br/>noindex · robots.txt · canonical conflicts]
    SA --> RD[Redirects<br/>chains · loops · 3xx targets]
    SA --> DP[Duplicates<br/>content · title · description]
    SA --> PF[Performance<br/>TTFB · HTML size · compression]
    SA --> IM[Images<br/>alt · broken · size]
    SA --> SC[Social tags<br/>OG · Twitter]
    SA --> LC[Localization<br/>hreflang]
    SA --> AI[AI discoverability<br/>bot access · readability]

    classDef pilot fill:#fde68a,stroke:#b45309,color:#000;
    classDef next fill:#bfdbfe,stroke:#1d4ed8,color:#000;
    class LK pilot
    class MT,H next
```

🟨 pilot · 🟦 next

| # | Group | Our code prefix | Ahrefs | GSC | Screen |
|---|---|---|---|---|---|
| 1 | HTTP status | `http.*` | ✅ Internal URLs | ✅ URL Inspection: page fetch | Overview |
| 2 | Links | `link.*` | ✅ Links · 4xx/5xx exports | — | **3. Broken links** |
| 3 | Meta data | `meta.*` | ✅ Content | — | 2. Meta data |
| 4 | Indexability | `index.*` | ✅ Indexability | ✅ URL Inspection: coverage, canonical | 4. * |
| 5 | Redirects | `redirect.*` | ✅ Redirects | — | 4. * |
| 6 | Duplicates | `dup.*` | ✅ Duplicates | — | 4. * |
| 7 | Performance | `perf.*` | ✅ Performance | — | 4. * |
| 8 | Images | `img.*` | ✅ Images | — | 4. * |
| 9 | Social tags | `social.*` | ✅ Social tags | — | 4. * |
| 10 | Localization | `hreflang.*` | ✅ Localization | — | 4. * |
| 11 | AI discoverability | `ai.*` | ✅ Beta | — | 4. * |

Severity: `error` · `warning` · `notice` (same three levels as Ahrefs).

Exact per-issue codes are filled from the real Ahrefs "All issues" ZIP, not invented upfront.
