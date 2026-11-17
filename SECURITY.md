# Security policy

Please report vulnerabilities privately through GitHub's **Report a vulnerability** button on the
Security tab of this repository, not in a public issue. Include the search text, request or page
content that triggers the problem and the MediaWiki and Meilisearch versions.

The extension turns page content and search text into Meilisearch requests and search results
into HTML, so these are in scope:

- markup or script injection through page content, titles, snippets, search text or the special
  pages
- a search or API request that reveals pages, revisions or text a reader cannot see in the wiki
- a way to read or change Meilisearch data, or learn the API key, from a browser
- a crafted search that makes Meilisearch or the wiki unavailable to others

Fixes land on the `main` branch. You can expect a first answer within a week.

Each security fix is announced as a GitHub Security Advisory on this repository. Wikis get the
fix by pulling the latest `main`.
