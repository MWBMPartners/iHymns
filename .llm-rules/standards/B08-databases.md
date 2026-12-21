# B8. Databases

**Part of:** LLM Standing Rules, Part B (standards). See `../00-core-rules.md`.
**Applies to:** all code that uses a database.
**Checked:** by cross-LLM review (A6) and the end-of-queue standards check (A11).

1. **Support MySQL and MariaDB** as standard.
2. **SQLite** (a database stored in a local file) is used **only when the developer explicitly asks for it**, for example for a host where MySQL or MariaDB can't be used.
3. **Microsoft SQL Server** is used **only when the developer explicitly asks for it**, for example for Windows-based hosting or Azure.
4. **To connect PHP to MySQL or MariaDB, always use MySQLi**, not PDO. Use MySQLi prepared statements for every query that includes any variable value.

   ```php
   // Prepared statement: the ? is a placeholder, filled in safely below.
   // Docs: https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
   $statement = $mysqli->prepare('SELECT id, name FROM users WHERE email = ?'); // Send the query shape to the database
   $statement->bind_param('s', $email); // Attach $email as a string ('s') to the placeholder
   $statement->execute(); // Run the query
   $result = $statement->get_result(); // Fetch the matching rows
   ```

5. **Guarding against SQL injection is mandatory. There are no exceptions.**
   - **Values** are always passed as bound parameters (`?` placeholders plus `bind_param()`), as in the example above. This is the safe form of escaping. Never build SQL by joining strings together with values.
   - **Names that can't be bound** (table names, column names, `ORDER BY` direction) must come only from a fixed list of allowed values written in the code, never directly from user input.
   - **If a prepared statement truly can't be used,** escape every value with `$mysqli->real_escape_string()` and record in a code comment why a prepared statement wasn't possible.
6. **When SQLite or SQL Server is used,** apply the same rules using that database driver's equivalent of prepared statements.
7. **Changes to a database's structure** are made only through numbered migration scripts (B13).
8. **Personal data** in databases follows B5 (minimum data, retention periods, encryption of sensitive data).
