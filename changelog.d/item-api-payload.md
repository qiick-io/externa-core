### Fixed

- **Item API.** Creating or updating an item with broken JSON, or with a `data` that is missing or not an object, answers 422. Before, `POST` created an empty item. The GraphQL mutations `createItem` and `updateItem` refuse the same payloads.
