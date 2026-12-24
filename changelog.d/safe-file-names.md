### Security

- **File names in ZIP downloads.** File and folder names with slashes, control characters, `.` or `..` are refused. ZIP downloads write every name, also one stored earlier, as a relative name that is safe on every system, and number duplicates instead of replacing a file. Before, an archive could contain an entry that some unzip tools write outside the target folder.
