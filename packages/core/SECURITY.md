# Security Policy

## Supported Versions

Only the newest Capell version gets fixes, including security fixes. An older version gets none: update all Capell packages together to the newest one before you ask for a fix. See the [support policy](https://docs.capell.app/operations/support-policy/).

## Reporting a Vulnerability

Report a vulnerability privately. Do not open a public GitHub issue or pull request for an undisclosed vulnerability.

1. Preferred: open the Security tab of the affected `capell-app` repository (or of [capell-app/capell](https://github.com/capell-app/capell) if you are unsure which one) and choose **Report a vulnerability**. GitHub keeps the report private and turns it into a draft security advisory that we work on with you.
2. Fallback: email [security@capell.app](mailto:security@capell.app) if you cannot use GitHub.

Include the affected package and version, a short reproduction, the impact, and any relevant logs or screenshots.

## Response Targets

| Step                                           | Target                                        |
| ---------------------------------------------- | --------------------------------------------- |
| Acknowledge your report                        | Within 2 business days                        |
| Fix for a critical vulnerability               | Within 7 days of your report                  |
| Fix for a high-severity vulnerability          | Within 30 days of your report                 |
| Fix for a medium or low-severity vulnerability | In a normal release, with no published target |

Fix targets run from your report; the acknowledgement target runs from when we receive it.

## After a Fix

When a fix is released we publish a GitHub security advisory that names the affected and patched versions, and request a CVE through GitHub. We coordinate the disclosure date with the reporter before publishing.
