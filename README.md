# Byte8 PlentyHorizon

Diagnostic snapshot, explain and knowledge services for the Byte8 PlentyONE connector. The module is the connector's **evidence source** for the Horizon support assistant (concept: `plenty.os/packages/__docs/CONCEPT_2026-11-14_AI_SUPPORT_ASSISTANT.md`, Horizon Phase 10). It never talks to a model provider and never calls PlentyONE.

## What it does

- **Snapshot** (`byte8_plenty_horizon_snapshot`): a redacted JSON bundle of the connector's state, built by cron (hourly by default, group `byte8_profile`) and on demand. Sections: `environment`, `client`, `cron`, `profiles`, `history`, `notifications`, `queues`, `entities`, `api_errors`, `integrity`, `pulsar`.
- **Explain**: everything the connector knows about one SKU, order or profile, plus the knowledge sections matching its problems.
- **Knowledge**: `docs/knowledge/*.md` split into sections by `##` heading and ranked per query, so a caller only receives the relevant parts.
- **Redactor**: every bundle passes `Byte8\PlentyHorizon\Model\Redactor` before it is stored or printed. Keys naming personal data or credentials are replaced, e-mail addresses and bearer tokens inside strings are masked.

## CLI

```
bin/magento byte8:support:snapshot [--refresh] [--summary] [--sku=] [--order=] [--profile=] [--since=24h] [--section=cron ...] [--compact]
bin/magento byte8:support:explain --sku=ABC | --order=100000123 | --profile=plenty_item_import
bin/magento byte8:support:knowledge barcode muss ausgefüllt sein [--limit=5] | --list | --section=item-export#barcode-error-muss-ausgef-llt-sein
```

Output is JSON on stdout; notes go to stderr, so the output can be piped.

## Configuration

Stores → Configuration → Byte8 → PlentyONE Support Diagnostics: cron expression, snapshots to keep, history window and row limits, connector log file, integrity and Pulsar toggles.

## Extending

- A new snapshot section implements `Api\Snapshot\SectionInterface` (extend `Model\Snapshot\Section\AbstractSection`) and is listed under `sections` in `etc/di.xml`.
- A new explain kind implements `Api\Explain\ResolverInterface` and is listed under `resolvers`.
- Knowledge: add or edit a Markdown file in `docs/knowledge`. First line `# Title`, optional `Module:` and `Tags:` lines, one `##` heading per section.

## Horizon gateway

The module registers the connector as a Horizon **diagnostics source** (`Byte8\Horizon\Api\Diagnostics\SourceInterface`, type `plenty`). With a diagnostics key issued under *Support diagnostics* on the store's page in the Horizon dashboard and pasted into Stores → Configuration → Byte8 → Horizon → Diagnostics Key, the gateway's `integration_sources`, `integration_snapshot`, `integration_explain` and `integration_knowledge` MCP tools serve the same snapshot, explain and knowledge output as the CLI. The diagnostics key unlocks nothing else on the store. No gateway connection is needed for the CLI.

## Dependencies

Requires the core connector modules (`byte8/module-core`, `module-profile`, `module-profile-notification`, `module-plenty-core`, `module-plenty-item`, `module-plenty-order`) and `byte8/module-horizon` ≥ 1.9 (free; works without a Horizon plan or gateway connection). Optional: `byte8/module-pulsar` (current health checks in the snapshot).
