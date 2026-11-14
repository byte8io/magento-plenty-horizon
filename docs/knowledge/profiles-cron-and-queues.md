# Profiles, schedules, cron and queues
Module: module-profile
Tags: profile, schedule, cron, history, queue, running, stuck, mass status, notification

## No cron, no sync

Every profile runs from Magento cron. `cron_schedule` must show recent `success` rows for the connector jobs (`plenty_item_import`, `plenty_item_export`, `plenty_order_export`, `plenty_stock_import`, ...). The snapshot's `cron.heartbeat.age_seconds` is the age of the last successful cron job of any kind; above a few minutes, cron is not running on the server. Connector jobs live in the cron groups `plenty_profile`, `plenty_order_profile`, `plenty_stock_profile` and `byte8_profile`; a group that is never run (for example a `cron:run --group` whitelist on the host) silently stops its profiles.

## Profile is enabled but never runs

`byte8_profile_schedule.status` is 0 (off) for a new profile. A profile does not run until its schedule is enabled and has a cron expression. The snapshot lists every schedule under `cron.profile_schedules` and next to each profile as `schedule.enabled`.

## Run stuck in running or processing

A history row (`byte8_profile_history`) or queue row (`byte8_profile_queue`) left in `running` or `processing` blocks further runs and is not unlocked automatically, typically after a PHP fatal, a killed process or a deploy during a run. The snapshot shows them under `profiles[].running` with their age. Resolution: confirm no process is still running, then set the row's status to `failed` (history) or `pending` (queue) and let the schedule continue.

## Profile history and messages

Each run writes one `byte8_profile_history` row per profile (`parent_id` = profile id, `type_id` = profile type, `status` = complete / failed / running ...). `message` is a JSON list of lists of `{message, status, metadata, timestamp}`, one inner list per batch. Message statuses: success, skipped, warning, error, critical, notice. The snapshot's `history.problem_summary` groups repeated error messages (digits and identifiers collapsed) so one root cause reads as one line with a count.

## Mass status on schedules throws TypeError

Selecting several schedules in the admin grid and applying a mass status action failed with a TypeError (`AbstractResource::updateStatus(): Argument #1 ($status) must be of type string, int given`) because the controller passed the status as an integer under strict types. Fixed in module-core d8f356a (`updateStatus` accepts `string|int`) and module-profile 6c90b50 (controller casts to string). Release module-core as 3.4.1 or later.

## Notification Center

`byte8/module-profile-notification` records structured failures in `byte8_profile_notification`: severity, type, title, message, source, exception class, stack trace, entity id and type, profile id. It is where stack traces live; the profile history only has the message. Email digests and real-time critical alerts are configured under Stores → Configuration → Byte8 → Profile Notifications. The snapshot includes recent notifications without stack traces.

## Queue cleanup

`byte8_profile_queue` holds generic work items keyed by `subject_type_id` and `subject_entity_id` (for example an order waiting for export). The cron job `byte8_profile_queue_cleanup` removes finished rows. Export-specific queues are `plenty_item_export_queue`, `plenty_stock_export_queue` (with `trigger_reason`, `attempts`, `next_attempt_at`) and `plenty_category_export_queue`.
