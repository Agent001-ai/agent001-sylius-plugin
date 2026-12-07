# Changelog

All notable changes to this project are documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.1.0] – 2026-12-07

### Added

- Own Messenger transport `agent001_sylius_ai_assistant` (Doctrine by default, DSN in `AGENT001_SYLIUS_AI_ASSISTANT_TRANSPORT_DSN`) with retries and the failure transport `agent001_sylius_ai_assistant_failed`; all plugin messages are routed there, so no request waits for Agent001.
- Taxon changes and mass changes (more than 50 products at once) queue one delayed full synchronization per channel (`RefreshCatalogMessage`) instead of many product messages; a request already waiting in the queue is not queued again.
- A requested full synchronization that finds one running fails with `CatalogSyncLockedException` and is retried a limited number of times.
- `discounts` (catalog promotions with the price before and after the discount, and the lowest price before the discount when the channel shows it) and `custom_fields` (weight, width, height, depth) for variants and simple products.
- `Agent001ProductDataEvent` to change the product and variant data before it is sent.

### Changed

- Product changes are buffered by the new `SyncScheduler` service, which dispatches them at the end of the request, command or worker message.
- `ProductReader` takes two new optional constructor arguments (`VariantExtrasReader`, event dispatcher).
- Catalog promotion recalculation, channel pricing changes made outside the admin panel and stock changes on orders are documented as synchronization triggers; they are detected on Doctrine flush.

### Upgrade

- See "Upgrading to 1.1.0" in the README: the plugin messages are routed to the plugin transport, which needs its own worker.

## [1.0.0] – 2026-11-24

### Added

- Connecting the store with an Agent001 account from the admin panel, without manual API keys.
- Agent assignment and taxon filter per sales channel.
- Full catalog synchronization per channel with progress in the admin panel, the `agent001:sync` console command and a daily `--due` schedule, processed through Symfony Messenger.
- Indexing status followed by the worker, so the widget appears without an admin visit.
- Real-time product synchronization detected on Doctrine flush.
- Storefront chat widget rendered through Twig Hooks.
- Order status lookup API at `/agent001/v1/orders/{number}` with rate limiting and CORS.
- English and Polish translations.

[1.1.0]: https://github.com/Agent001-ai/agent001-sylius-plugin/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/Agent001-ai/agent001-sylius-plugin/releases/tag/1.0.0
