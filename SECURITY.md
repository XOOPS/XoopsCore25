# XOOPS Security Policy

XOOPS takes the security of our software products and services seriously, which includes all source code repositories managed through our GitHub organizations. 
This documentation provides guidelines and standard procedures regarding maintaining security with our software.

## Supported Versions

| Version  | Status            | Bug fixes until | Security fixes until |
|----------|-------------------|-----------------|----------------------|
| 2.7.x    | Current           | Supported       | Supported            |
| 2.5.11.x | Long-term release | 2027-05-15      | 2028-05-15           |
| < 2.5.11 | Not supported     | Ended           | Ended                |

When a new release line ships, the previous line receives bug fixes for 12 months.
A long-term release also receives security fixes, and fixes needed to run on
supported PHP versions, for 24 months after the new line ships.

Only the latest release in each line is supported. Please upgrade to it before
reporting an issue.

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues.**

Instead, please report (suspected) security vulnerabilities privately through
**[GitHub Security Advisories](https://github.com/XOOPS/XoopsCore25/security/advisories/new)**. You will receive a response from
us within 48 hours. If the issue is confirmed, we will release a patch as soon
as possible depending on complexity, and you'll receive a credit in our changelog.

Please use a descriptive title for your report. After the initial
reply to your report, the security team will endeavor to keep you informed of
the progress being made towards a fix and announcement.

In addition, please include the following information along with your report:

* Your name and affiliation (if any).
* A description of the technical details of the vulnerabilities. It is very
  important to let us know how we can reproduce your findings.
* Type of issue (e.g. buffer overflow, SQL injection, cross-site scripting, etc.)
* Full paths of source file(s) related to the manifestation of the issue
* The location of the affected source code (tag/branch/commit or direct URL)
* Any special configuration required to reproduce the issue
* Step-by-step instructions to reproduce the issue
* Proof-of-concept or exploit code (if possible)
* Impact of the issue, including how an attacker might exploit the issue

This information will help us triage your report more quickly.
