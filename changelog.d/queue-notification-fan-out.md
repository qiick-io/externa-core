### Changed

- **API keys:** the create dialog preselects the read-only `reader` role instead of the first role in the list, which was usually `admin`. When `reader` is not offered, a role has to be chosen.

### Fixed

- **Notifications:** sending a chat message or submitting an item for review no longer waits while every subscriber or reviewer is checked and notified. The queue does this in batches of 100, and a retried batch notifies nobody twice. The unread badges of collection subscribers are updated the same way; people who have the chat open still see theirs at once.

### Upgrade notes

- Approval notifications (submitted, approved, rejected) and the unread badges of collection subscribers now need a running queue worker, as chat notifications already did.
