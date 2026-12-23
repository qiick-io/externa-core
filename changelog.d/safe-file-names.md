### Security

- **File names in ZIP downloads.** File and folder names with slashes, control characters, `.` or `..` are refused, and ZIP downloads replace them in names stored earlier. Before, an archive could contain an entry that some unzip tools write outside the target folder.
