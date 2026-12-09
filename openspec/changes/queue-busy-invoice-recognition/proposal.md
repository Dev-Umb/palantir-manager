## Why
Valid hotel invoices reached the AI queue during a capacity shortage and were marked as failed when the ordinary error retry budget expired.
## What Changes
Recognize unambiguous standard lodging lines locally under the existing allowance rules. Delay capacity-limited batch work while preserving successful files and ordinary error handling.
## Impact
Batch recognition jobs and their tests. No database migration or approval workflow changes.

Scanned invoice verification uses Ubuntu zxing-cpp-tools and libzxing3. Only the scanned single-invoice path with matching independent evidence can use its invoice number.
