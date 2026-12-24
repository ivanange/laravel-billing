# Design

**How many tries.** In each round at least one transaction gets through, so N confirmations at the same moment need up to N tries. Measured with 6 real processes on MariaDB with the rule on: 5 tries always failed, 6 always passed (5 runs each). The constant is 10. A short random pause between tries keeps the same ones from meeting again.

**Why not Laravel's `$attempts`.** It also starts again after a lock timeout, which takes 50 seconds by default, so ten tries could take over eight minutes. It does not pause either. The helper does not start again after a lock timeout, and starts no new try after 10 seconds.

**Longest time.** With the default settings, a webhook that hits a lock timeout ends after about 50 seconds, as before this change. With conflicts first, it ends at most 10 seconds plus one last try later. A try normally takes well under a second.

**When all tries fail.** The error comes out as before and nothing is saved. An online payment stays pending, and `billing:reconcile-payments` confirms it later without a new webhook.

**After the commit.** An error thrown by a listener after the commit never starts the work again, even when it looks like a conflict.

**Refunds.** The provider is called outside any transaction, so it is never called again. Recording the refund, and flagging one that could not be recorded, both start again.
