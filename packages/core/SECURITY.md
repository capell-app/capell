# Security Policy

## Supported Versions

Each Capell 1.x minor receives security fixes for at least 24 months from its release date. The latest 1.x minor remains supported while 1.x is the current major. After the next major release, the latest 1.x minor receives security fixes for at least 12 months; the existing 24-month commitment for each minor also remains in force. The end-of-life date therefore cannot be stated until the next major is released. Upgrade all installed Capell foundation packages together to the same supported release before requesting a fix.

## Reporting a Vulnerability

Report a vulnerability privately. Do not open a public GitHub issue or pull request for an undisclosed vulnerability.

1. Preferred: open the Security tab of the affected `capell-app` repository (or of [capell-app/capell](https://github.com/capell-app/capell) if you are unsure which one) and choose **Report a vulnerability**. GitHub keeps the report private and turns it into a draft security advisory that we work on with you.
2. Fallback: email [security@capell.app](mailto:security@capell.app) if you cannot use GitHub.

Include the affected package and version, a short reproduction, the impact, and any relevant logs or screenshots.

## Response Targets

| Step                                           | Target                                        |
| ---------------------------------------------- | --------------------------------------------- |
| Acknowledge your report                        | Within 2 business days                        |
| Fix for a critical vulnerability               | Within 7 days of confirming it                |
| Fix for a high-severity vulnerability          | Within 30 days of confirming it               |
| Fix for a medium or low-severity vulnerability | In a normal release, with no published target |

Targets run from the day we confirm the impact and affected versions after triage. If a fix needs longer, we tell you why and agree a date with you before the target passes.

## After a Fix

When a fix is released we publish a GitHub security advisory that names the affected and patched versions, request a CVE through GitHub, and credit the reporter unless they ask us not to. We coordinate the disclosure date with the reporter before publishing.
