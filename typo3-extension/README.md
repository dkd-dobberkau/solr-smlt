# dkd/solr-semantic-mlt — TYPO3 Extension

TYPO3 integration for the Solr Semantic More Like This (SMLT) plugin. Provides a content element and Fluid ViewHelper to display semantically related documents on TYPO3 pages.

## Compatibility

This extension talks to the SMLT Solr plugin over HTTP, so a single TYPO3
build works against both Solr lines. Deploy the matching plugin JAR to
your Solr installation:

| Apache Solr | Plugin JAR (from this repo's releases) |
|---|---|
| 9.10.1 | `solr-semantic-mlt-*-solr9.jar` |
| 10.0.0 | `solr-semantic-mlt-*-solr10.jar` |

The TYPO3 extension itself requires no changes when switching Solr versions.

## Installation

```bash
composer require dkd/solr-semantic-mlt
```

Requires TYPO3 v13.4+ and EXT:solr 13.1+.

## Setup

See [Documentation/Setup.md](Documentation/Setup.md) for full installation and configuration instructions, including:

- Solr configset setup (ddev)
- Registering an embedding model (OpenAI, Ollama)
- Re-indexing TYPO3 content
- Using the content element and Fluid ViewHelper
- Template customization and troubleshooting

## License

Licensed under the [Apache License, Version 2.0](../LICENSE).
