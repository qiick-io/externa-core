### Security

- **Collections outside a role's grants.** A role with grants on some collections and global collection permissions could read the fields of every other collection, rename it, change its fields and layout, delete or restore it, and overwrite singleton content. The assistant could do the same, copy sample items, import rows and restore items. These actions now need the matching grant on that collection, and relation pickers list only readable collections. Collection packs and imports that extend an existing collection also need the global edit permission (GHSA-8vmc-7fxx-h8cp).
- **Answers to a write.** The REST API, GraphQL and the assistant return the values of a created or changed item only when the caller may read that item. Before, a caller could change an item it cannot read and receive its values.
- **Several roles.** Field and item rules of a person's roles are combined per action, so a role that may only change items no longer widens what the person can read.

### Upgrade notes

- **Collection grants now cover the collection itself.** Once a role has grants on some collections, its members need the matching grant on a collection as well as the global permission:
  - **Read** to open its fields.
  - **Update** to change settings, fields, layout and existing singleton content, or to restore the collection.
  - **Create** to save singleton content for the first time.
  - **Delete** to delete it.
- Before, the global permissions were enough for every collection. Super-admins and roles without any collection grant are unchanged. Do not remove the last collection grant of a role to work around this: such a role reaches every collection its global permissions allow.
- **Collection packs and assistant imports.** Adding fields to an existing collection now needs the global edit permission plus Read and Update on that collection. Updating items of an existing collection with `upsert_key` needs Create and the global show permission as well. An import that creates its collection needs only the global create permission, with or without `upsert_key`. Both apply also to roles without collection grants, which need only the global permissions. Importing rows into existing fields needs only the global create permission plus Read and Create. An upsert matches only items and key fields the person can read and change; any other row is added as a new item.
- **API keys.** Three checks apply to a schema change over MCP:
  - The key's scope: `collections:write`, which includes reading, and its collection list if it has one.
  - The grants of the key's role: once the role has any collection grant, it needs Read and Update on the collection. The scope does not replace the Read grant. A key can therefore add fields to a collection it just created only after you grant that collection in **Settings → Roles**. A role without any collection grant works as before.
  - The grants of the key's owner, by the same rule.
- The answer to a write now contains only what the caller may read. A key or person that may create or change an item but not read it, because of a missing Read grant or an item filter, gets an empty `data`. The assistant also needs the global show permission of the person to return values. The write itself still succeeds.
- **Several roles.** Field and item rules are now combined per action. A role that may only update a collection no longer widens what another role lets the person read, and the other way round. Check people with several roles if they relied on that.
