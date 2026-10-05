# Security policy

## Supported versions

The latest 1.x release of the Basic Cycle Counts plugin receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the steps to reproduce and the versions of the plugin and Inventoros you used. We acknowledge reports within three working days and tell you when a fix is released.

## What the plugin guards

- Every write route is in the web group (session, CSRF) and checks the step's plugin permission and core permission on the server; API routes use Sanctum and core's `api.permission` check, so a scoped token needs the `cycle-counts.count` ability.
- Every query is scoped to the signed-in user's organization: another organization's count answers "not found".
- Warehouse restrictions apply to every count, line and history row.
- Blind counts: expected quantities are left out of every response a counter receives (pages, JSON and API), not hidden in the browser.
- Approval is a separate person from the submitter, and stock changes only through core services inside one transaction, so a count is booked once.
