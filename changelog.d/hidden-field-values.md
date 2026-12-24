### Security

- **Values of hidden fields.** Item and singleton pages, revisions, item drafts in the activity log, chat titles and "Preview as role" no longer send the values of fields the person may not read. Before, only the form hid them. Sorting, the calendar, similarity search, import matching, item counts in assistant answers and field conversion no longer reveal them indirectly.

### Upgrade notes

- **Field rules now apply on the server to the pages and answers listed here.** Roles whose field rules hide a field could still find its value in the page source of an item, a singleton or a revision, and in item drafts in the activity log. Sorting, the calendar, similarity search, import matching and field conversion could reveal it indirectly. If such a field held secrets, treat them as disclosed to the members of those roles. For these roles, similarity search now compares text only, and the calendar needs a readable date field. Converting a field type is refused for roles with an item filter or without Read and Update on that field, because it reads and rewrites the value of every item.
