# 0012 Adopt themed outline form actions

## Status

Accepted

## Date

2026-12-15

## Context

Actions in content, field configuration and settings forms had neutral outlines.

## Decision

Adopt the fleet form action pattern. Section-level secondary actions use the shared primary-outline Button and a leading icon. Field action rows fill the field width and stack where labels need more room.

## Alternatives rejected

Recolour every outline button. Neutral outlines serve other roles throughout the product.

## Consequences

The Button override can be removed when the product registry pin includes the shared variant.

## Links

- [Fleet decision and shared Button](https://github.com/qiick-io/app-ui/pull/472)
- [Product adoption](https://github.com/qiick-io/externa-core/pull/984)
