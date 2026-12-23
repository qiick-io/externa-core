### Security

- **Values of hidden fields.** Item and singleton pages, revisions, item drafts in the activity log, chat titles and "Preview as role" no longer send the values of fields the person may not read. Before, only the form hid them. Lists and exports no longer sort by such a field, and converting a field needs access to its value on every item.

### Upgrade notes

- If a field hidden by a role's field rules held secrets, treat them as disclosed to the members of that role: earlier releases sent the value in the page source.
- Roles with an item filter, or without Read and Update on a field, can no longer convert its type.
