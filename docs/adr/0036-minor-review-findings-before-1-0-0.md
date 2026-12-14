# 0036 Minor Review Findings Fixed Before Each Package 1.0.0

## Status
Accepted

## Context
Minor review findings (nitpicks, style issues, non-blocking improvements) were being deferred to post-1.0 patches.

## Decision
- Minor review findings must be fixed before a package reaches 1.0.0. They are not deferred to post-1.0 patches.
- **Alternative rejected**: Defer minor findings to post-1.0 patches. Rejected because it normalises shipping known issues at the stability milestone and complicates the first patch release with a backlog of trivial fixes.

## Reason
The 1.0.0 tag signals a stable, production-ready API. Accumulating known minor issues at the stable release erodes confidence and creates technical debt that must be addressed in patch releases anyway. Fixing them before 1.0.0 keeps the initial stable release clean and sets a quality baseline.

## Consequences
- Package 1.0.0 releases have zero known minor issues
- Clean quality baseline for each package
- First patch release focuses on actual bugs, not accumulated nits

## Links
- Related: 0017 Migrations Freeze at First Stable Release
- Related: 0034 Security and Release Standards Decisions
- Related: 0027 Pre-1.0 Extractions