# Employees module, explained line by line

Nov 29, 2026 · @yusuf el hmdo

## 1. The big picture

The Employees module keeps one file per person, with the 125 input fields of the workbook's «دليل الحقول». Its one rule: **no value enters a file unless a change set carrying it was approved**. Everything else in the module serves that rule.

Three ideas carry the whole module:

1. **The file holds approved values only.** The `employees` table is "what we agreed is true". A value still waiting for review is not in it.
2. **Every change is a change set.** A change set is one submission. Its items are the fields it changes, each with the old value and the new one. Approved change sets *are* the history, and the database refuses to rewrite them.
3. **Six fields identify the person, and they lock.** Once the administrator approves them, nobody can change them, the administrator included. The database refuses it too.

### The folders

| Folder | What it holds | Files |
| --- | --- | --- |
| `Database/Migrations` | The tables, their checks and their triggers | 3 |
| `Database/Seeders` | «دليل الحقول» copied into the `field_definitions` table | 1 |
| `Enums` | The fixed sets of values: change-set kind and status, file status, update cycle | 4 |
| `Models` | One PHP class per table | 5 |
| `Support` | The rules: the field catalogue, value checking, labels, the identity lock, completeness, warnings, the list query | 11 |
| `Actions` | The operations that change data: submit, decide, apply, lock, edit a field's definition | 5 |
| `Http` | The API: 3 controllers, 9 requests (input checking), 5 resources (output shape) | 17 |
| `Console` | Two commands: the nightly identity check and a demo-data generator | 2 |
| `routes.php` | The 15 API addresses and who may call each | 1 |

The module is 4,246 lines of PHP in 49 files. It is tested by 34 tests in `tests/Feature/Employees`.

### How a request travels

Every write follows the same path, the project's convention:

1. **Route** (`routes.php`): checks the user is signed in, active, and holds the permission.
2. **Request** (`Http/Requests`): checks the shape of the input (is `values` an array, is the note short enough).
3. **Controller** (`Http/Controllers`): a thin layer. It calls one Action and wraps the result in a Resource.
4. **Action** (`Actions`): does the work inside a database transaction, and writes the audit log in the same transaction.
5. **Resource** (`Http/Resources`): turns the result into the JSON the desktop app reads.

The picture below follows one change from its submission to the file.

&#91;embedded content: one change, from submission to the file · 7 steps, 1 decision\]

A reviewer's own change goes straight to the file; anyone else's waits, and only another reviewer can approve it. Even then, a value that changed meanwhile makes the approval fail rather than overwrite it.

### How to read the rest

Each section quotes the code with its real line numbers, then explains it line by line in plain words. Where many lines repeat one pattern (the 125 columns of the table, for example), I explain the pattern once and point out the exceptions. Every place where I found a flaw is marked **Criticism**. Section 11 ranks them all, with the fixes.

## 2. The database

Three migrations build five tables, 53 checks and eight triggers. The database is the last guard: even a bug in PHP, or someone typing SQL by hand, cannot break the main rules.

### 2.1 The `employees` table (`2026_11_24_000100_create_employees_table.php`, 349 lines)

```php
18  DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
20  Schema::create('employees', function (Blueprint $table) {
21      $table->uuid('id')->primary();
24      $table->string('file_status', 20)->default('pending');
26      $table->string('search_name', 500)->nullable();
27      $table->decimal('completeness', 5, 2)->default(0);
28      $table->jsonb('missing_fields')->default('{}');
```

| Line | What it does, in plain words |
| --- | --- |
| 18 | Turns on PostgreSQL's `pg_trgm` extension. It splits text into 3-letter pieces, so a search for part of a name is fast (used by the index on line 295). |
| 21 | The key is a UUID, a random 36-character id. Nobody can guess the next file's address, and ids never clash when data is merged. |
| 24 | Where the file stands: `pending` (added, waiting), `active`, `rejected` or `withdrawn`. New files start as `pending`. |
| 26 | The name prepared for searching (letters unified, see section 9). Stored, so the list can search it with an index. |
| 27 | The completeness percentage, 0.00 to 100.00. Stored for the same reason: the list sorts and filters on it. |
| 28 | The empty counted fields, grouped by cycle, as JSON: `{"monthly": ["phone", ...]}`. |

**Lines 30–279: the 125 fields.** Every field follows one pattern: a comment with the workbook's column letter and Arabic label, then one column.

```php
44  // J: الجنس
45  $table->foreignId('gender_id')->nullable()->constrained('genders')->restrictOnDelete();
52  // O: الرقم الوطني
53  $table->string('national_number', 20)->nullable();
```

- Every field is `nullable()`: the workbook has many empty cells, and a file may be completed over months.
- A **list** field (gender, blood type, job status…) is a foreign key to that list's own table (line 45). `restrictOnDelete()` means the database refuses to delete a list item that a file uses. Items are archived instead, never deleted.
- Text fields have a length limit (`string('national_number', 20)`), money is `decimal(14, 2)` (exact, never a float), yes/no fields are `boolean`, dates are `date`.
- The six organisational columns of the workbook (U and AP:AT) are one column, `org_unit_id` (line 95), pointing to a unit of the structure tree.

```php
281 $table->foreignUuid('created_by')->nullable()->constrained('staff_users')->restrictOnDelete();
282 $table->timestampTz('activated_at')->nullable();
283 $table->timestampsTz();
285 $table->index('file_status');  ... 290 $table->index('completeness');
```

| Line | What it does |
| --- | --- |
| 281 | Who added the file. |
| 282 | When its addition was approved (shown as «تاريخ التقديم»). |
| 283 | `created_at` and `updated_at`, with time zone. |
| 285–290 | Indexes on the columns the list filters on most: status, unit, contract end, completeness. An index is a sorted copy that makes a filter fast. |

```sql
293 CREATE UNIQUE INDEX employees_personal_number_unique ON employees (personal_number) WHERE personal_number IS NOT NULL
294 CREATE UNIQUE INDEX employees_national_number_unique ON employees (national_number) WHERE national_number IS NOT NULL
295 CREATE INDEX employees_search_name_trgm ON employees USING gin (search_name gin_trgm_ops)
```

- **293–294:** two files can never share a personal number or a national number. The `WHERE ... IS NOT NULL` part lets many files have none yet.
- **295:** the 3-letter index that makes "name contains" searches fast.

**Lines 297–341: 43 checks.** They repeat four patterns:

| Pattern | Example (line) | Meaning |
| --- | --- | --- |
| A list of allowed values | `file_status IN ('pending', 'active', 'rejected', 'withdrawn')` (299) | Nothing else can be stored. |
| No digits in a name | `first_name !~ '[0-9٠-٩]'` (302) | `!~` means "does not match". Latin and Arabic digits are both refused. `btrim(first_name) <> ''` refuses a name of spaces. |
| A range | `birth_date BETWEEN DATE '1900-01-01' AND DATE '2200-12-31'` (306) | Catches typing mistakes such as year 20226. |
| A format | `national_number ~ '^[0-9]{5,20}$'` (307), `phone ~ '^\+?[0-9]{6,20}$'` (321) | 5 to 20 digits; a phone is digits with an optional `+`. |

Two checks are rules, not formats:

- **340, `employees_contract_dates_order`:** a contract cannot end before it starts.
- **341, `employees_unapproved_file_is_empty`:** a file that is not active holds no first name, national number or personal number. The values of a waiting file live in its change set, not here.

> **Criticism 2.1:** line 341 checks only three of the 125 columns. A pending file with a phone number would pass. The check should say "every field is empty", or be renamed so it does not promise more than it checks.

> **Criticism 2.2:** the limits live in two places: this migration (column sizes, ranges) and `FieldCatalogue` (section 3). Nothing tests that they agree. If someone raises a limit in one place only, the API accepts a value that the database then refuses with a raw 500 error.

> **Criticism 2.3:** `birth_date` accepts dates up to 2200 here. The rule "not in the future" exists only in PHP. That is acceptable (the database cannot know "today in Damascus"), but it is worth knowing.

### 2.2 The review tables (`2026_11_24_000200_create_employee_review_tables.php`, 166 lines)

Four tables: the field definitions, the change sets, their items, and the cycle reviews.

**`field_definitions` (lines 17–32)** is «دليل الحقول» as rows: one row per field, keyed by the field's name (`key`). It stores the label, section, workbook column, type, list, and the two things a manager may edit: `cycle` and `counts_for_completeness`. Line 32 allows only the five cycles.

**`employee_change_sets` (lines 35–77)** is one submission:

| Line | Column | Meaning |
| --- | --- | --- |
| 37 | `employee_id` | The file it is for. `restrictOnDelete`: a file with history can never be deleted. |
| 38 | `kind` | `create`, `update`, `review` (later also `movement`, added by the Records module). |
| 39–40 | `cycle`, `period` | For a cycle review only: `monthly` and `2026-11`, for example. |
| 41 | `status` | `pending`, then `approved`, `rejected` or `withdrawn`. |
| 43 | `needs_identity_review` | It changes an identity field, so only `identity.review` may approve it. |
| 45–46 | `submitted_by`, `submitted_at` | Who sent it, and when. |
| 48 | `self_approved` | A reviewer sent it and it was applied at once. |
| 49–51 | `reviewed_by`, `reviewed_at`, `review_note` | The decision. |

The checks on lines 59–77 describe a consistent row:

- **63–67:** a `review` has a cycle and a period; nothing else has either.
- **68–72:** a pending set has no decision yet; an approved or rejected one has a reviewer and a time; a withdrawn one has a time only (its author took it back).
- **73:** a refusal must have a reason.
- **74–76, the "four eyes" check:** an approved set is `self_approved` if and only if its reviewer is its author. You cannot hide a self-approval by setting the flag to false.
- **80–84:** a unique index allows one waiting-or-approved confirmation per file, cycle and period. Two people cannot confirm November twice.

**`employee_change_items` (lines 86–97)** is one field of a set: `field`, `old_value`, `new_value`. The values are stored as `jsonb` (line 92–93), so one column can hold text, a number, `true` or `null`. Line 95 allows each field once per set.

**`employee_reviews` (lines 100–115)** records that a cycle was confirmed for a period, who confirmed it and who approved it. Line 111 allows one per file, cycle and period.

**The triggers (lines 119–155)** make the history permanent. A trigger is a small program the database runs before a change.

```sql
120 CREATE OR REPLACE FUNCTION employee_history_refuse_change() ...
122     RAISE EXCEPTION '% is append-only', TG_TABLE_NAME ...
126 CREATE TRIGGER employee_change_items_append_only BEFORE UPDATE OR DELETE ON employee_change_items ...
```

- **120–124:** one function that always refuses. Every trigger below calls it.
- **126–137:** items and reviews can never be updated, deleted or emptied (`TRUNCATE`). Change sets can never be deleted or emptied.
- **139–154, `employee_change_sets_decided_once`:** a change set may be updated only while it is pending, and only its decision columns. Its author, kind, time, cycle and identity flag are frozen from the start.

> **Criticism 2.4:** the frozen list (lines 144–146) leaves out `note`. While a set waits, its note could be rewritten by SQL. Minor, since no code does it, but the list should be complete.

> **Criticism 2.5:** nothing in the database ties a value in `employees` to its last approved item. The PHP code writes the file only through `ApplyChangeSet`, but a manual `UPDATE employees SET phone = ...` would change a value with no history. The identity fields are protected by a trigger (2.3); the other 119 are protected only by discipline.

### 2.3 The identity lock (`2026_11_25_000100_lock_employee_identity.php`, 89 lines)

```php
19  $table->timestampTz('identity_locked_at')->nullable();
20  $table->foreignUuid('identity_locked_by')->nullable()->constrained('staff_users')->restrictOnDelete();
21  $table->char('identity_hash', 64)->nullable();
```

Three new columns: when the identity was locked, by whom, and its fingerprint (64 hexadecimal characters, see section 8).

- **28–31:** either all three are empty (not locked) or all three are set, and the fingerprint looks like a real one.
- **32:** only an active file can be locked.

The trigger `employees_identity_locked` (lines 36–76) runs before every update of a file:

| Lines | What it checks |
| --- | --- |
| 40–42 | The file was not locked before this update: allow anything. |
| 44–47 | The lock's time or author changed: refuse. A lock is never undone. |
| 49–56 | Any of the six identity fields **that had a value** now has another value (or none): refuse. `IS DISTINCT FROM` treats "value became empty" as a change too. |
| 59–64 | `filled` is true when an empty identity field gets its first value. |
| 66–68 | The fingerprint changed but no field was filled: refuse. The fingerprint may change only together with a first filling. |

The trigger cannot check that the new fingerprint is *correct*: the key that makes it is not in the database, by design. The nightly check (section 8) does that.

> **Criticism 2.6:** the Records module's migration `2026_11_28_000100` rewrites the Employees table's `employee_change_sets_kind` check to add `movement`. One module changing another module's table works, but it hides a dependency: reading this module alone, you would think `movement` is impossible.

## 3. The field catalogue

The fields are described twice on purpose: in PHP (`FieldCatalogue`, fixed, part of the code) and in the database (`field_definitions`, where a manager may change two things). The seeder copies the first into the second.

### 3.1 `Support/FieldCatalogue.php` (213 lines)

```php
16  final class FieldCatalogue
18      public const SECTIONS = [ 'id' => 'التعريف', 'personal' => 'البيانات الشخصية', ... ];
39      public const FIELDS = [
41          'personal_number' => ['column' => 'C', 'label' => 'الرقم الذاتي', 'section' => 'id', 'cycle' => 'once',
                                 'type' => 'code', 'max' => 50, 'unique' => true, 'counts' => true, 'identity' => true],
```

- **Line 16, `final class`:** nobody may extend it. It is a list of facts, not something to change by inheritance.
- **Lines 18–37:** the 18 sections of the form, short key to Arabic title.
- **Lines 39–165:** the 125 fields, one line each. Read line 41 left to right: workbook column C, its label, its section, entered once, of type `code`, at most 50 characters, unique across files, counted for completeness, part of the identity.

The `type` decides everything about a field: how it is cleaned, checked and shown. There are 16 types: `text`, `longtext`, `name` (no digits), `code`, `digits` (keeps leading zeros, so "0551" stays "0551"), `phone`, `email`, `date`, `year`, `rate` (0–100), `int`, `decimal`, `money`, `bool` (yes, no, or unknown), `list` and `org_unit`.

```php
168 public static function keys(): array          { return array_keys(self::FIELDS); }
173 public static function has(string $key): bool  { return array_key_exists($key, self::FIELDS); }
179 public static function get(string $key): array { return self::FIELDS[$key]; }
185 public static function identityKeys(): array
187     return array_keys(array_filter(self::FIELDS, fn (array $f) => $f['identity']));
```

- **168–182:** three small helpers: all field names; "is this a field?"; one field's description.
- **185–188:** the six identity fields: keep the fields whose `identity` is true, return their names.

```php
197 public static function valuesShape(array $required = [], string $indent = '            '): string
202     $type = match ($field['type']) { 'bool' => 'bool', 'int', 'year', 'list', 'org_unit' => 'int', ... };
208     $lines[] = in_array($key, $required, true) ? "{$key}: {$type}" : "{$key}?: {$type}|null";
```

**197–212** writes the 125 fields as a PHP type description, for the API documentation (Scramble reads it from the request classes). A test compares it with the copies in `StoreEmployeeRequest` and `UpdateEmployeeRequest`, so they cannot drift apart.

### 3.2 `Database/Seeders/FieldDefinitionsSeeder.php` (77 lines)

```php
25  foreach (FieldCatalogue::FIELDS as $key => $field) {
26      $definition = FieldDefinition::query()->find($key) ?? new FieldDefinition;
27      $isNew = ! $definition->exists;
29      $definition->forceFill([ 'key' => $key, 'label_ar' => ..., 'type' => ..., 'identity' => ..., 'sort_order' => ++$order ]);
40      if ($isNew) {
41          $definition->forceFill(['cycle' => $field['cycle'], 'counts_for_completeness' => $field['counts']]);
45      $definition->save();
```

| Line | What it does |
| --- | --- |
| 25–27 | For each catalogue field: load its row, or start a new one. Remember whether it is new. |
| 29–38 | Always copy what belongs to the code: label, section, column, type, list, identity flag, order. |
| 40–43 | Copy the cycle and the completeness flag **only for a new row**. After that, they belong to the managers, and re-running the seeder never overwrites their choice. |
| 48–69 | The same for the 13 document kinds of the Documents module, with type `document`. |
| 71 | Empty the in-memory cache (3.4). |
| 73–75 | If a field was added, recompute every file's completeness, because the total changed. |

This is why the seeder is "re-run safe": running it on every start (the deployment does) changes nothing the managers set.

> **Criticism 3.1:** the seeder adds and updates but never retires. A field removed from the catalogue would stay in `field_definitions`, still counted. Every file would then show it as missing forever, and completeness could never reach 100%. It cannot simply be deleted either, because old change items point to it. It needs a `retired` flag.

### 3.3 `Models/FieldDefinition.php` (43 lines)

The model of the `field_definitions` table. Lines 26–30 say its key is the text `key`, not a number. Line 32, `$fillable = []`, means no value can be mass-assigned from a request: code must set each column on purpose with `forceFill` (the project rule D-016). Lines 34–42 turn `cycle` into the `Cycle` enum and the flags into true/false when read.

### 3.4 `Support/FieldDefinitions.php` (46 lines)

```php
13  private static ?Collection $cache = null;
18      return self::$cache ??= FieldDefinition::query()->orderBy('sort_order')->get()->keyBy('key');
```

- **13, 18:** the definitions are read from the database **once** and kept in a static variable. `??=` means "use the cache if it is set, otherwise load and set it". A request that checks completeness for 25 files reads the table once, not 25 times.
- **21–24, `forget()`:** empties the cache after a change.
- **27–45:** filters: the fields of one cycle; the fields without the documents; the counted fields.

> **Criticism 3.2:** a static cache lives as long as the PHP process. With PHP-FPM that is one request, so it is correct today. If the project ever adds a long-running worker (a queue, Octane), a manager's change would not be seen until the worker restarts. The tests already had to call `forget()` in `setUp` for this reason.

> **Criticism 3.3:** line 39 declares the constant `DOCUMENT` between two methods. PHP allows it, but constants are normally at the top, where a reader looks for them.

### 3.5 `Actions/UpdateFieldDefinition.php` (74 lines)

A manager ticks or unticks "counts for completeness", or changes a cycle.

```php
24  return DB::transaction(function () use ($definition, $counts, $cycle, $actor) {
25      $definition = FieldDefinition::query()->lockForUpdate()->findOrFail($definition->getKey());
36      if (! $definition->isDirty()) { return $definition; }
40      $definition->forceFill(['updated_by' => $actor->getKey()])->save();
41      FieldDefinitions::forget();
42      $files = self::recomputeAll();
44      AuditTrail::record('employees.field_definition_updated', $actor, [...]);
```

| Line | What it does |
| --- | --- |
| 24 | Everything below happens in one transaction: all of it, or none. |
| 25 | Read the row again and lock it, so two managers cannot change it at the same moment. |
| 26 | Remember the old values for the audit log. |
| 28–34 | Apply only what was sent. |
| 36–38 | Nothing changed: stop, write nothing. |
| 40–42 | Save, empty the cache, recompute every active file. |
| 44–49 | Log who changed what, from what, to what, and how many files followed. |

```php
60  Employee::query()->where('file_status', FileStatus::Active)->orderBy('id')->chunkById(500, function ($employees) use (&$count) {
62      EmployeeDerived::refresh($employee);
64      if ($employee->isDirty()) { $employee->saveQuietly(); }
```

**60–70** walks the active files 500 at a time (so 4,000 files are never all in memory), recomputes each, and saves only those whose values changed.

> **Criticism 3.4 (measured):** on the 4,000 demo files, one tick of a checkbox runs **12,010 queries and takes 19.2 seconds**, inside one transaction. During those seconds the manager waits, and every file being saved is locked against other changes. The cause is per-file queries: the unit's level and the attached documents are looked up one file at a time (section 9). Loading the levels and documents for 500 files at once would remove almost all of them.

## 4. Models and enums

An **enum** is a closed list of values with a name for each, so the code writes `ChangeSetStatus::Pending` instead of the bare text `'pending'`, and a typo becomes an error instead of a silent bug. A **model** is the PHP face of one table: reading a row gives a model, saving a model writes the row.

### 4.1 The four enums (`Enums/`, 135 lines together)

| Enum | Values | Extra behaviour |
| --- | --- | --- |
| `ChangeSetKind` | `create`, `update`, `review`, `movement` | `label()`: «إضافة موظف», «تعديل بيانات»… |
| `ChangeSetStatus` | `pending`, `approved`, `rejected`, `withdrawn` | `label()` |
| `FileStatus` | `pending`, `active`, `rejected`, `withdrawn` | `label()` |
| `Cycle` | `once`, `monthly`, `quarterly`, `semi_annual`, `annual` | `reviewed()`, `windowColumn()`, `periodOf()` |

Each one is a `string`-backed enum (`enum ChangeSetStatus: string`): its value is the exact text stored in the database, and the model turns the text back into the enum when it reads the row.

`Cycle` (58 lines) carries the cycle rules:

```php
31  public static function reviewed(): array { return [self::Monthly, self::Quarterly, self::SemiAnnual, self::Annual]; }
43  public function windowColumn(): string { return 'review_window_'.$this->value; }
48  public function periodOf(CarbonImmutable $day): string
50      return match ($this) {
51          self::Monthly => $day->format('Y-m'),                                   // 2026-11
52          self::Quarterly => $day->format('Y').'-Q'.$day->quarter,              // 2026-Q4
53          self::SemiAnnual => $day->format('Y').'-H'.($day->month <= 6 ? 1 : 2), // 2026-H2
54          self::Annual => $day->format('Y'),                                    // 2026
55          self::Once => 'once',
```

- **31–34:** the four cycles that are confirmed periodically; `once` fields are entered once and never reviewed.
- **43–45:** the name of the settings column holding this cycle's window in days, for example `review_window_monthly`. The branch settings say how long a confirmation stays valid.
- **48–57:** the period a day belongs to. `match` picks the branch for this cycle. 29 November 2026 is `2026-11`, `2026-Q4`, `2026-H2` and `2026`.

> **Criticism 4.1:** `periodOf()` answers `'once'` for the `once` cycle (line 55), a value no code uses and the database refuses. It exists only because `match` must cover every case. Throwing an error there would say the truth: a `once` field has no period.

### 4.2 `Models/Employee.php` (116 lines)

```php
47  use HasUuids;
50  protected $fillable = [];
52  protected $attributes = ['file_status' => 'pending', 'missing_fields' => '{}', 'completeness' => 0];
54  protected function casts(): array
63      foreach (FieldCatalogue::FIELDS as $key => $field) {
64          $casts[$key] = match ($field['type']) {
65              'date' => 'date:Y-m-d',
66              'bool' => 'boolean',
67              'int', 'year', 'list', 'org_unit' => 'integer',
68              default => null,
72      return array_filter($casts);
```

| Line | What it does |
| --- | --- |
| 47 | `HasUuids`: Laravel makes the UUID when a new file is saved. |
| 50 | Nothing is mass-assignable. `Employee::create($request->all())` would set nothing, so a request can never write a field directly. |
| 52 | The defaults of a new model, the same as the table's. |
| 56–61 | Fixed casts: the status as an enum, `missing_fields` as a PHP array, two times as dates. |
| 63–70 | One cast per field, **built from the catalogue**: dates become date objects, yes/no becomes true/false, list ids become integers. Money and decimals get no cast on purpose: they stay text such as `"350000.00"`, which is exact. A float would turn 0.1 + 0.2 into 0.30000000000000004. |
| 72 | `array_filter` drops the `null` entries (the fields with no cast). |
| 75–103 | Relations: the unit, who locked the identity, who created the file, its change sets, its waiting change sets (oldest first), its cycle reviews. |
| 105–110 | `fullName()`: first, father and family name joined by spaces; `null` when all three are empty. |
| 112–115 | `isActive()`: the file's addition was approved. |

### 4.3 `Models/EmployeeChangeSet.php`, `EmployeeChangeItem.php`, `EmployeeReview.php`

The same pattern. Each declares `$fillable = []` (except the item, see below), its casts and its relations.

- **`EmployeeChangeSet`** (85 lines): casts `kind`, `cycle` and `status` to their enums (46–48). `items()` (61–64) returns the items in the order they were written. `isPending()` (81–84).
- **`EmployeeChangeItem`** (32 lines): line 19, `$timestamps = false`, because an item is never updated and its set has the times. Line 21 allows `field`, `old_value`, `new_value` to be filled together, which is safe because only `SubmitEmployeeChanges` creates items. Line 25 casts both values from JSON, so `"05551234567"` comes back as text and `true` as true.
- **`EmployeeReview`** (46 lines): line 25, `UPDATED_AT = null`, because a review row is never updated (the database forbids it). Line 33 reads `reviewed_on` as a date.

> **Criticism 4.2:** `EmployeeReview` reads `reviewed_on`, and `Employee` reads every date field, as midnight **UTC** (the application's time zone). "Today" in the code is midnight **in Damascus**, three hours earlier. Comparing the two in days gives answers that are off by one on some days. Section 9 shows the measured effect on ages and contract days.

> **Criticism 4.3:** the `Employee` docblock says "Nothing writes a field but ApplyChangeSet". That is true for the 125 fields, but four other places write the row: the lock (section 8), the completeness recompute (3.5), and the refusal or withdrawal of an addition (`file_status`). The sentence should say "field" more carefully, so a reader does not think the row itself is untouchable.

## 5. Values: checking them and showing them

Two classes stand between the outside world and the database. `FieldValues` turns what people type into one exact form and refuses what is wrong. `ValueLabels` turns stored ids back into the words people read.

### 5.1 `Support/FieldValues.php` (166 lines)

The central idea is the **normal form**: one way of writing each value. "8", "8.0" and "٨" must be the same rate; " 0991 " and "٠٩٩١" the same phone. Without it, a change set would record a "change" from "8.00" to "8" that changes nothing.

`validate()` (lines 29–79) works in four steps:

```php
31  $unknown = array_diff(array_keys($values), FieldCatalogue::keys());
39  foreach ($values as $key => $value) { $prepared[$key] = self::prepare($key, $value); }
46  foreach (array_keys($prepared) as $key) { $rules['values.'.$key] = self::rules($key); $names[...] = ...['label']; }
51  $validator = Validator::make(['values' => $prepared], $rules, [], $names);
52  $validator->after(function ($validator) use ($prepared, $checkItems) { ... });
70  $validator->validate();
74  foreach ($prepared as $key => $value) { $normal[$key] = self::normal($key, $value); }
```

1. **31–35, refuse unknown fields.** `array_diff` keeps the names sent that are not in the catalogue. Any of them: 422, naming them. A typo in a field name is never silently ignored.
2. **39–41, clean (`prepare`).** See the table below.
3. **43–70, check.** Each field gets its rules from `rules()`, and its Arabic label as its name (line 48), so an error reads «حقل الرقم الوطني …» and not "values.national\_number". The `after` hook (52–68) runs once the basic rules pass: a list item must exist and not be archived (60–62); a unit likewise (64–66). `$checkItems = false` skips these queries for the import, which checked all items in bulk already.
4. **74–76, normalise (`normal`).** The result is what gets compared and stored.

`prepare()` (82–111) cleans the raw input:

| Lines | Step | Example |
| --- | --- | --- |
| 84–90 | Text: runs of spaces become one, ends trimmed; empty text becomes `null` | `"  سامر  "` → `"سامر"`; `"  "` → `null` |
| 94–96 | Arabic digits become Latin, for number-like types | `"٠٩٩١"` → `"0991"` |
| 98–100 | Phone: spaces, dashes and brackets removed | `"(0991) 234-567"` → `"0991234567"` |
| 102–104 | Digits: spaces removed | `"055 512"` → `"055512"` |
| 106–108 | Email: lower case | `"Ali@X.com"` → `"ali@x.com"` |

`rules()` (114–135) is one `match` on the type. For example: `name` is text of at most 100 characters with no digit (122); `digits` must be only digits, between the field's minimum and maximum length (123); a `date` must be `YYYY-MM-DD`, from 1900, and **not after today in Damascus** when the field is marked `past` (126); `money` has at most two decimals and is not negative (131).

`normal()` (138–154) gives each type its one form: whole numbers as integers, yes/no as `true`/`false`, rates and money as text with exactly two decimals (`"8.00"`), dates as `"YYYY-MM-DD"`, everything else as text. `current()` (157–160) reads a file's stored value **through the same function**, so stored and submitted values can be compared with `===`.

> **Criticism 5.1 (tested, a real bug):** the Arabic-digit conversion (line 94) lists the number-like types but **not `code`**, the type of «الرقم الذاتي». I added a throwaway test: a file with personal number `771` and a second file with personal number `٧٧١` are **both accepted**, as two different people. The unique index cannot catch it, because the two texts differ. The personal number is the key every record uses to name an employee, so this is the most serious flaw in this section. The fix is one word: add `'code'` to the list on line 94. Existing data should be checked for such pairs first.

> **Criticism 5.2:** rates and money are normalised through a float (`number_format((float) $value, 2)`, line 149). For the largest allowed amount (999,999,999,999.99, 14 digits) a float is still exact, so nothing is wrong today. But the safety depends on that limit; a text-based rounding would not.

> **Criticism 5.3:** the `name` rule hard-codes `max:100` (line 122) instead of reading it from the catalogue, like the other types. It matches the column today; it is a third copy of the same fact (see Criticism 2.2).

### 5.2 `Support/ValueLabels.php` (130 lines)

A list field stores an id (`gender_id = 1`); people want to read «ذكر». Looking up each label alone would cost one query per value: on a list of 25 files with four list fields, 100 queries. `ValueLabels` collects first and asks once.

```php
26  public function add(string $field, mixed $value): void
34      if ($f['type'] === 'list') { $this->wanted[$f['list']][(int) $value] = true; $this->resolved = false; }
40  private function resolve(): void
46      foreach ($this->wanted as $list => $ids) {
47          $missing = array_diff(array_keys($ids), array_keys($this->items[$list] ?? []));
53          foreach (DB::table(ListCatalogue::table($list))->whereIn('id', $missing)->get([...]) as $row) {
```

| Lines | What it does |
| --- | --- |
| 26–38 | `add()`: note that this id of this list will be needed. Nothing is read yet. |
| 40–59 | `resolve()`: for each list, one query fetching all the needed ids not fetched before (`array_diff`, line 47). |
| 62–76 | `display()`: the words for a value: the item's label, the unit's path («الفرع / القسم»), «نعم» or «لا», or the value itself. |
| 97–108 | `ref()`: a list or unit value as `{id, name_ar, archived}`, the shape the hiring system already uses. |
| 110–129 | Units: the whole structure tree is loaded once and every unit's path is built from it. |

The pattern is right: callers `add()` everything, then display. Section 10 shows one caller that forgets.

> **Criticism 5.4:** small untidiness. The docblock of `$items` (line 18) omits the `archived` key the code stores. `ref()` calls `item()` twice for one value (line 104). Two properties are declared between methods (lines 117–118). And the structure tree is loaded twice, once for paths and once for archived units, because `OrgUnitTree::all()` keeps no cache. None changes a result; together they make the class harder to trust at a glance.

## 6. Creating and changing a file

Every way into a file ends in one method, `SubmitEmployeeChanges::record()`. There are five ways in: a new file, a change, a cycle confirmation, an approved movement (from Records) and an import row (from Imports).

### 6.1 The requests (`Http/Requests/`)

A request class checks the **shape** of the input before any code runs; the meaning is checked later by `FieldValues`.

- **`SubmitValuesRequest`** (24 lines): `values` must be a non-empty array (line 14), `note` at most 1,000 characters (15). `values()` (20–23) returns the array as sent.
- **`StoreEmployeeRequest`** and **`UpdateEmployeeRequest`** (151 lines each) extend it. Almost all their lines are one long comment: the 125 fields with their types, for the API documentation (3.1). Store marks the five required fields; Update marks none.
- **`ReviewCycleRequest`** (24 lines): `cycle` is one of the four periodic cycles; `values` may be empty, which means "I checked, nothing changed".

### 6.2 The controller (`Http/Controllers/EmployeeController.php`)

```php
69  public function store(StoreEmployeeRequest $request, SubmitEmployeeChanges $action): JsonResponse
71      $set = $action->create($request->values(), $request->validated('note'), $request->user());
73      return (new ChangeSetResource($set->load(['items', 'submitter', 'reviewer', 'employee'])))->response()->setStatusCode(201);
```

Laravel builds `$request` (running its checks) and `$action` (with its dependencies) before line 71 runs. The controller passes the values, the note and the signed-in user to the action, and answers **201 Created with the change set**, not with the employee: the caller learns whether its change was applied or waits. `update()` (77–82) and `review()` (85–90) are the same three lines.

### 6.3 `Actions/SubmitEmployeeChanges.php` (319 lines)

```php
35  public const REQUIRED_TO_CREATE = ['personal_number', 'national_number', 'first_name', 'father_name', 'family_name'];
37  public function __construct(private readonly ApplyChangeSet $apply) {}
```

**35:** a new file needs the personal number, the national number and the three names; everything else may come later. **37:** the action receives `ApplyChangeSet` from Laravel, because a reviewer's own change is applied at once.

**`create()` (40–61):**

| Line | What it does |
| --- | --- |
| 42 | Clean and check every value (section 5). |
| 43–50 | Any required field empty: 422, one message per missing field, in Arabic. |
| 52 | Start a transaction. |
| 53–54 | Save an **empty** file row, status `pending`, with its author. The values do not go in the row: they go in the change set. |
| 56 | Keep only the values that were filled. |
| 57 | The national and personal numbers must be free (below). |
| 59 | Record the change set. |

> **Criticism 6.1 (tested, a real bug):** `create()` never calls `ensureContractOrder()`. `update()`, `review()` and `fromImport()` all do. I tested it: an administrator adding a file whose contract ends before it starts gets **a 500 error** ("violates check constraint employees\_contract\_dates\_order") instead of the Arabic 422 message. From data entry, the bad file waits in the queue, and the 500 hits the reviewer who approves it. Fix: one line after 57, `$this->ensureContractOrder($employee, $items);`, plus a test.

**`update()` (64–86):**

| Line | What it does |
| --- | --- |
| 66–68 | Nothing sent: 422. |
| 70 | Clean and check. |
| 73 | Read the file again **and lock it** (`lockActive`, 187–196). Two changes to one file are handled one after the other. A file that is not active is refused. |
| 74 | Keep only the values that really differ from the approved ones (`changes`, 203–218), each with the approved value beside it. |
| 76–78 | Nothing really changed: 422 «لم يتغير شيء». No empty change set is ever stored. |
| 80 | Identity: a locked value is refused; any identity field makes the set the administrator's (`guardIdentity`, 224–229). |
| 81–82 | The contract's order; free numbers. |
| 84 | Record. |

**`review()` (150–185)** is `update()` with three differences: only the cycle's fields are allowed (153–160); the period is computed from today in Damascus (163); and if this file's cycle already has a waiting or approved confirmation for the period, it is refused (168–176). The unique index of 2.2 backs this check if two requests race.

**`fromMovement()` (94–101)** and **`fromImport()` (111–143)** are the doors for the Records and Imports modules. Both are applied at once, because a reviewer already approved the movement or the import.

> **Criticism 6.2:** `fromMovement()` skips the identity, contract and uniqueness checks. It is safe today, because no movement writes those fields (they write the unit, statuses, position, title and dates such as `discharge_date`). But nothing says so in the code, so a future movement type that sets a contract date would reach the database check and fail with a 500. A comment, or the same checks, would protect it.

> **Criticism 6.3:** `fromImport()` names only the **first** missing required field (line 119); `create()` names all of them. The import reports by line, so it should give the same full list.

**The helpers (187–263):**

- **`ensureContractOrder` (231–239):** takes the new start and end, or the stored ones, and refuses an end before the start. Line 236 complains only if this change touches a contract date, so an old bad pair never blocks an unrelated change.
- **`ensureUnique` (242–263):** for the national and personal numbers, refuses a value held by another file (`$inFile`, 250) **or waiting in another file's pending change** (`$waiting`, 251–255). Line 253 compares inside the JSON column: `new_value = to_jsonb(?::text)`. Two people cannot both be added with one number while both wait.

**`record()` (265–318), where every path ends:**

```php
268 $set->forceFill([ 'employee_id' => ..., 'kind' => $kind, 'status' => ChangeSetStatus::Pending, 'needs_identity_review' => $identity, ... ])->save();
282 EmployeeChangeItem::query()->insert(array_map(fn ($field, $value) => [ ... 'old_value' => json_encode($old[$field] ?? null), 'new_value' => json_encode($value) ], ...));
290 $applied = $kind === ChangeSetKind::Movement || $importId !== null || ReviewRights::appliesAtOnce($author, $identity);
293 AuditTrail::record('employees.change_submitted', $author, [...]);
305 if ($applied) {
307     $this->apply->handle($set, $employee, $approver, $self);
309     AuditTrail::record('employees.change_approved', $approver, [...]);
317 return $set->refresh();
```

| Line | What it does |
| --- | --- |
| 267–279 | Save the change set as **pending**. Even a change that applies at once starts pending, then becomes approved, so the trigger of 2.2 sees the one allowed move. |
| 282–287 | Save all items in **one** insert (the import needed this: 4,000 files × 30 fields one by one was too slow). Values are written as JSON text by hand, because a bulk insert skips the model's casts. |
| 290 | Applied at once? Yes for a movement, for an import, or when the author may review it (`ReviewRights`, section 7). |
| 291 | Who approves: the import's reviewer if given, otherwise the author. |
| 293–303 | Log the submission, with the fields' names (never their values: the log is not a second copy of the data). |
| 305–315 | If applied at once: write it into the file (section 7), then log the approval, marked self-approved when approver and author are one person. |
| 317 | Return the set as the database now has it. |

> **By design, worth knowing:** a new file is **not** marked `needs_identity_review` (line 59 passes `false`), although it carries all six identity fields. So a supervisor's new file applies at once. That follows D-034: the file becomes active but its identity is not locked, and it appears in the administrator's list `GET /employees?identity_locked=0` until the administrator locks it (section 8).

## 7. Reviewing: who decides, and what approval does

Three classes: `ReviewRights` says who may decide; `DecideChangeSet` records the decision; `ApplyChangeSet` writes an approved set into the file.

### 7.1 `Support/ReviewRights.php` (33 lines)

```php
18  public static function appliesAtOnce(StaffUser $author, bool $touchesIdentity): bool
20      return $author->hasPermission('entries.review') && (! $touchesIdentity || $author->hasPermission('identity.review'));
23  public static function ensureCanDecide(StaffUser $reviewer, EmployeeChangeSet $set): void
25      if ($set->submitted_by === $reviewer->getKey()) { throw new AuthorizationException(__('employees.own_change')); }
29      if ($set->needs_identity_review && ! $reviewer->hasPermission('identity.review')) { throw ...; }
```

- **20:** your own change applies at once if you are a reviewer, and, when it touches an identity field, you are also an identity reviewer. Read it as: "reviewer AND (not identity OR identity reviewer)".
- **25–27:** nobody decides their own pending change. This is the "four eyes" rule, also enforced by the database (2.2).
- **29–31:** an identity change needs `identity.review`.

Permissions are checked here, by name, and not by role. A role is only a bundle of permissions the administrator may edit.

### 7.2 `Actions/DecideChangeSet.php` (117 lines)

Three outcomes, each in a transaction, each starting the same way:

```php
101 private function lockPending(EmployeeChangeSet $set): array
103     $employee = Employee::query()->lockForUpdate()->findOrFail($set->employee_id);
104     $set = EmployeeChangeSet::query()->lockForUpdate()->findOrFail($set->getKey());
106     if (! $set->isPending()) { throw ValidationException::withMessages([...'not_pending'...]); }
```

**103–104 lock the file first, then the set.** The order matters. If one request locked A then B while another locked B then A, each would wait for the other forever (a deadlock). Every action in this module locks the file first. **106:** a set decided by someone else a second ago is refused, not decided twice.

| Outcome | Lines | What happens |
| --- | --- | --- |
| Approve | 26–42 | Check the rights (30), apply (32), log (34–38). |
| Reject | 44–74 | Check the rights; status `rejected` with the reason (50–55); a refused **addition** marks the file `rejected` (57–59); log; notify the author with the reason (68–70). |
| Withdraw | 76–98 | Only the author (81–83); status `withdrawn` (85); a withdrawn addition marks the file `withdrawn` (87–89); log. |

A refused or withdrawn file is never deleted. Its empty row stays, so its change set (and the values it proposed) remains in the history.

> **Criticism 7.1:** line 69 builds the notification's kind by hand: «إضافة ملف», «مراجعة دورة», «تعديل ملف». `ChangeSetKind::label()` already says «إضافة موظف», «مراجعة دورية», «تعديل بيانات». The author sees one word in the notification and another in the queue for the same thing. It should call `$set->kind->label()`.

> **Criticism 7.2:** `DecisionRequest` chooses its rules by looking at the address: `str_ends_with($this->path(), '/reject')`. Renaming the route would silently turn a required reason into an optional note. Two request classes, or a route name check, would be safer.

### 7.3 `Actions/ApplyChangeSet.php` (119 lines): the one place a field is written

```php
32  $items = $set->items()->get();
35  IdentityLock::ensureChangeable($employee, $items->pluck('new_value', 'field')->all());
37  if ($set->kind !== ChangeSetKind::Create) {
38      $stale = $items->filter(fn ($item) => FieldValues::current($employee, $item->field) !== $item->old_value);
40      if ($stale->isNotEmpty()) { throw ValidationException::withMessages(['change_set' => __('employees.change_stale', [...])]); }
47  foreach ($items as $item) { $employee->setAttribute($item->field, $item->new_value); }
```

| Line | What it does |
| --- | --- |
| 35 | The identity may have been locked **after** this set was sent. A locked value is refused now too. |
| 37–45 | **The stale check.** Each item remembers the value the author saw. If the file's value is no longer that one (someone else's change was approved meanwhile), the whole set is refused, naming the fields. The reviewer never approves a change against a value nobody saw. This is the best rule in the module: without it, two changes would silently overwrite each other (a "lost update"). |
| 47–49 | Write each new value into the file. |
| 51–54 | An approved addition makes the file active, with its approval time. |
| 57 | Does the set touch an identity field? |
| 59–65 | Already locked: refresh the fingerprint (an empty identity field was just filled). Not locked, and the approver is an identity reviewer, and the set adds the file or changes its identity, and it is not an import: **lock it now**. |
| 67 | Recompute the search name and completeness (section 9). |
| 69–73 | Save. If the database refuses for a duplicate number (two files raced), turn its error into the Arabic message (`uniqueViolation`, 105–118). |
| 75–81 | Mark the set approved, with its reviewer. |
| 83–88 | Log the lock, if it happened. |
| 90–101 | A cycle confirmation also writes its `employee_reviews` row, dated today in Damascus. |

> **Criticism 7.3:** `$lockedNow` is created only inside the `elseif` (line 64) and read on line 83 as `$lockedNow ?? false`. It works, but a variable that exists only sometimes is easy to break. `$lockedNow = false;` before line 59 would say the intent.

> **Criticism 7.4:** `uniqueViolation()` finds the index by searching the error **message** for its name (line 112). It works with PostgreSQL's English messages; a server set to another language for its messages would still include the index name, so this is probably safe, but reading `$e->errorInfo` for the constraint would not depend on wording at all.

## 8. Locking the identity

The lock has three layers: PHP refuses the change with a clear message; the database trigger (2.3) refuses it whatever the PHP does; and a nightly fingerprint check catches anyone who went around both.

### 8.1 `Support/IdentityLock.php` (96 lines)

```php
22  public const REQUIRED = ['first_name', 'father_name', 'family_name'];
34  public static function ensureChangeable(Employee $employee, array $items): void
40      $locked = array_values(array_filter(
41          array_intersect(array_keys($items), FieldCatalogue::identityKeys()),
42          fn (string $key) => $employee->getAttribute($key) !== null,
43      ));
```

- **22:** a lock needs at least the three names.
- **34–50, `ensureChangeable`:** of the fields being changed, keep the identity fields (41) that already hold a value (42). Any left: refuse, naming them in Arabic. An identity field that is still empty passes: it may be filled once.
- **53–60, `lock`:** set the time, the locker and the fingerprint. The caller saves.
- **63–68, `refreshFingerprint`:** after an empty identity field is filled, the fingerprint must cover the new value.

```php
70  public static function fingerprint(Employee $employee): string
72      $parts = array_map(fn (string $key) => $key.'='.(string) FieldValues::current($employee, $key), FieldCatalogue::identityKeys());
74      return hash_hmac('sha256', implode("\x1f", $parts), self::key());
77  public static function intact(Employee $employee): bool
79      return ! self::isLocked($employee) || hash_equals((string) $employee->identity_hash, self::fingerprint($employee));
```

**What a fingerprint is.** Line 72 writes the six fields as one text, such as `personal_number=77120␟first_name=سامر␟…`. The separator `\x1f` is a control character nobody types, so two different identities can never join into the same text. Line 74 runs that text through **HMAC-SHA256** with a secret key. The result is 64 characters. The same text and key always give the same 64 characters; any change, even one letter, gives completely different ones; and without the key nobody can compute it, or work backwards from it to the national number.

**79:** a file is intact if it is not locked, or if its stored fingerprint equals a fresh one. `hash_equals` compares in constant time, so the comparison's speed reveals nothing about the stored value.

**82–95, `key()`:** reads `hr.identity_hash_key` (falling back to `APP_KEY`), decodes a `base64:` key, and fails loudly if there is none. A silent empty key would make every fingerprint worthless.

> **Criticism 8.1:** the fingerprint is computed from `FieldValues::current()`, that is, from the PHP normal form, not from the raw stored text. If a future release changes how `normal()` writes a type, every locked identity would suddenly look "broken" to the nightly check, although no one touched it. The fingerprint should be computed from the raw column values, which only the database changes.

### 8.2 `Actions/LockEmployeeIdentity.php` (56 lines)

The administrator's button for a file whose addition a supervisor approved (6.3).

| Line | What it does |
| --- | --- |
| 22–23 | Transaction; read the file again and lock it. |
| 25–27 | Only an active file. |
| 29–31 | Already locked: refuse. |
| 33–37 | The three names must be filled. |
| 39–43 | An identity change still waiting: refuse. Otherwise the waiting change would be locked out the moment it is approved. |
| 45–46 | Lock and save. |
| 48–51 | Log it, with the names of the identity fields that were filled (an empty one may still be filled once). |

### 8.3 `Console/VerifyIdentityCommand.php` (54 lines)

Runs every night at 02:30 Damascus time.

| Line | What it does |
| --- | --- |
| 27 | Every locked file, 500 at a time, by id (`chunkById` is safe even while rows change). |
| 31–33 | Not intact: remember its id. |
| 37–41 | All intact: print the count, finish with success. |
| 43 | Otherwise write a `critical` line in the log, |
| 44 | write an audit event, |
| 46–52 | print the ids, finish with failure. |

> **Criticism 8.2:** a broken fingerprint means someone changed an identity behind the application's back, the most serious event this module can detect. Yet nobody is **told**. The log line sits in a file on the server, the audit event waits for someone to look, and the scheduler's output is not read by anyone. The command should notify every holder of `identity.review` in the application, as the contract reminders already do.

## 9. Reading a file

Reading is where the workbook's formulas live. The project splits them in two (decision D-035): what depends only on the file is **stored** when the file changes (search name, completeness); what depends on today is **computed** when read (age, days left on the contract).

### 9.1 The list: `Support/EmployeeQuery.php` (110 lines) and `EmployeeIndexRequest` (52 lines)

The request accepts 16 filters, plus sorting and paging, and checks each one's type: `q` at most 100 characters, `per_page` from 5 to 100, `sort` one of five columns. `build()` turns them into one SQL query:

| Lines | Filter | How |
| --- | --- | --- |
| 21 | File status | `active` unless asked otherwise. |
| 23–25 | `q` | A name or the start of a number (`search`, below). |
| 27–30 | Unit | With every unit under it by default (`unitAndBelow`, 99–109: a recursive SQL query that walks down the tree). |
| 32–36 | Six list fields | Equal to the id. |
| 38–40 | Contract ends within N days | Between today and today + N, in Damascus. |
| 42–49 | Overdue cycle | No confirmation of that cycle since today minus its window (`whereNotExists`). |
| 52–56 | Debts | A debt with something left to pay, from the Records module. |
| 58–70 | Identity locked, completeness below, has pending | Simple conditions. |
| 72–79 | Order | One of five columns; empty values last (`NULLS LAST`); then by id, so pages never shuffle rows of equal value. |

```php
89  $digits = ArabicText::digitsToAscii(trim($text));
91  if (preg_match('/^[0-9]+$/', $digits) === 1) {
92      $query->where(fn ($w) => $w->where('employees.personal_number', 'like', $digits.'%')->orWhere('employees.national_number', 'like', $digits.'%'));
94      $query->where('employees.search_name', 'ilike', '%'.addcslashes(ArabicText::searchKey($text), '%_\\').'%');
```

**`search()` (87–96):** if the text is only digits (Arabic digits count), it finds files whose personal or national number **starts with** it. Otherwise it searches the name: `searchKey` unifies the spellings (أ إ آ ٱ become ا, ى becomes ي, ة becomes ه, short vowels and ـ are dropped), and `addcslashes` escapes `%` and `_`, so a typed `%` is a character, not a wildcard. The trigram index of 2.1 serves this "contains".

**The controller's `index()` (34–57)** pages the result, then fetches what the rows need **in bulk**: one `ValueLabels` for every list value, one query for every row's cycle status, one for pending counts, one for debts. A page of 25 files costs a fixed number of queries, whatever the page size. `EmployeeSummaryResource` (60 lines) then builds each row from those prepared maps.

> **Criticism 9.1:** the prepared maps are handed over through **static properties** of the resource class (`EmployeeSummaryResource::$labels = ...`, lines 48–54). That is global state: if one request ever built two lists, the second would read the first one's maps. Passing them through the resource's constructor would be explicit.

### 9.2 Stored: `Support/EmployeeDerived.php` (121 lines)

`refresh()` (19–30) is called whenever a file's values change. It joins the names and the nickname into `search_name` (21–25), and recomputes `completeness` and `missing_fields` (27–29).

`completeness()` (35–81) counts the counted fields:

| Lines | What it does |
| --- | --- |
| 37–41 | The counted fields, from the definitions (managers may change them). None: 100%. |
| 46 | Which documents the file has, read only if a document kind counts. |
| 48–58 | For each counted field: a document counts as filled when a current approved file of its kind exists; any other field when it holds a value. Empty: add it to its cycle's missing list. |
| 62–68 | The workbook counts «المستوى التنظيمي الأول» and «الثاني» apart, so one unit counts twice: the second time only if the unit is at least two levels deep. That is how the total becomes the workbook's 73. |
| 72–78 | Order the missing lists by cycle. |
| 80 | Filled × 100 ÷ total, two decimals. |

Note line 54: a `false` answer («لا») counts as filled, because "no" is an answer; only `null` (unknown) is missing.

> **Criticism 9.2:** `unitLevel()` (117–120) asks the database for one unit's level, and `attachedKinds()` (106–115) for one file's documents. Each call is one query **per file**. That is fine for one file, and the reason a full recompute takes 12,010 queries (Criticism 3.4).

### 9.3 Computed: `Support/EmployeeComputed.php` (78 lines)

| Lines | Value | Rule |
| --- | --- | --- |
| 18–21 | «العمر» | Whole years from the birth date to today. |
| 27–39 | «سنوات الخدمة» | From the earliest of assignment, appointment and contract signature, to the discharge date or today; days ÷ 365.25, one decimal (the workbook's formula). |
| 42–57 | Service start and end dates | The same two dates, so the app can show years, months and days. |
| 60–65 | «المتبقي على انتهاء العقد» | Days from today to the contract's end; negative once it has ended. |
| 68–77 | `code()` | The fixed code of a list item (`discharged`, `active`…), so rules never depend on a label someone may rename. |

> **Criticism 9.3 (measured, a real bug):** "today" is midnight in Damascus (UTC+3), but a stored date is read as midnight UTC (Criticism 4.2). Their difference is a whole number of days **plus three hours**, and `(int)` cuts the fraction. I checked the edge days on today's date:
>
> | Case | Correct | Shown |
> | --- | --- | --- |
> | Contract ended yesterday | −1 | **0** |
> | Contract ended 10 days ago | −10 | **−9** |
> | Contract ends today, or tomorrow | 0, 1 | 0, 1 |
> | Birthday today, 30 years old | 30 | **29** |
>
> So a contract that ended yesterday shows the orange "ends in 0 days" warning instead of the red "ended" one, and everyone is one year younger on their birthday. The same values feed the PDF forms, the Excel export and the contracts dashboard. The tests pass because they never test the edge days. Fix: compare dates as dates, for example by building both from `Y-m-d` in the Damascus zone before `diffInDays`, plus tests for yesterday, today, tomorrow and the birthday.

### 9.4 Warnings: `Support/EmployeeWarnings.php` (49 lines)

The workbook's red and orange cells, shown on the file but never blocking a save (D-037), because the missing piece is often not known yet.

| Lines | Warning |
| --- | --- |
| 25–27 | Job status «مسرّح» but no discharge date. |
| 29–31 | Status «فعال» but the job status says the person left. |
| 33–39 | The contract has ended, or ends within 30 days. |
| 41–45 | A cycle's confirmation is overdue. |

### 9.5 Cycles: `Support/ReviewStatus.php` (81 lines)

`forMany()` (23–74) answers, for many files at once: per cycle, the last confirmation, when the next is due, and whether it is overdue. Lines 30–34 find the last date per file and cycle in one grouped query; 40–42 load the periods. Lines 49–51: due = last confirmation + the cycle's window. Line 67: overdue when never confirmed, or the due date has passed.

> **Criticism 9.4:** lines 40–42 load **every** confirmation those files ever had, only to find the latest period and whether this period is done. With monthly confirmations that grows by 12 rows per file per year, forever. Two small grouped queries would return the same answer at a constant cost.

> **Criticism 9.5:** the docblocks describe shapes that no longer match. `ReviewStatus` returns `cycle`, `cycle_label`, `window` and `days_since`, which its `@return` does not list; `EmployeeWarnings` adds a `cycle` key its `@return` does not list. The API documentation is generated from such comments, so the app's developers read the incomplete shape. Also `days_since` (line 62) has the same time-zone cut as 9.3.

### 9.6 The full file: `Http/Resources/EmployeeResource.php` (133 lines)

| Lines | What it builds |
| --- | --- |
| 32–48 | The waiting changes, grouped by field, each with who sent it and when. |
| 52–56 | Every field's approved value, in the normal form. |
| 61–74 | Id, status, name, dates, and the identity lock. «تاريخ التقديم» is the approval day in Damascus (68). |
| 75–89 | Per field: label, section, cycle, type, whether it is locked, the value, the words to show, the list item, and the waiting values beside it. |
| 91–106 | The computed values, the debts, the number of documents attached. |
| 107–118 | Completeness: the percentage, "61 of 73", and the missing fields by cycle. |
| 119–130 | Warnings, cycles, and the list of waiting change sets. |

The file is shown with what waits beside what is approved. A reviewer sees both without opening the queue.

> **Criticism 9.6 (a question for the owner more than a bug):** anyone with `employees.view` receives all 125 fields: salary, weapons, health, the guardian's national number. There is no field-level permission. If some readers (data entry of one branch, the general manager) should not see salaries or health, the resource needs a filter by permission.

### 9.7 History and cycles

- **`history()` (controller, 121–143):** the approved items of a file, newest first, optionally one field only, 10 to 200 per page. Each row (`HistoryItemResource`, 48 lines) says from what to what, who sent it and who approved it.
- **`reviews()` (102–118):** the four cycles' status, then every confirmation ever made, newest first.

## 10. Routes, the review queue and the demo generator

### 10.1 `routes.php` (37 lines)

Line 9 wraps everything in `auth:staff` (a valid token from an approved device) and `staff.active` (the account is not deactivated). All addresses start with `/api/v1/staff`.

| Method and address | Permission | What it does |
| --- | --- | --- |
| `GET field-definitions` | signed in | «دليل الحقول»: every field, its type, limits, cycle and flags. |
| `PUT field-definitions/{key}` | `settings.manage` | Change a field's cycle or completeness flag (3.5). |
| `GET employees` | `employees.view` | The list with its filters (9.1). |
| `GET employees/{id}` | `employees.view` | One file (9.6). |
| `GET employees/{id}/reviews` | `employees.view` | Its cycles and confirmations. |
| `GET employees/{id}/history` | `employees.view` | Its approved changes. |
| `GET employee-changes` | `employees.view` | The review queue. |
| `GET employee-changes/{id}` | `employees.view` | One submission. |
| `POST employees` | `employees.create` | Add a file. |
| `PATCH employees/{id}` | `employees.update` | Change fields. |
| `POST employees/{id}/reviews` | `employees.update` | Confirm a cycle. |
| `POST employees/{id}/identity/lock` | `identity.review` | Lock the identity (8.2). |
| `POST employee-changes/{id}/approve` | `entries.review` | Approve. |
| `POST employee-changes/{id}/reject` | `entries.review` | Refuse with a reason. |
| `POST employee-changes/{id}/withdraw` | signed in (own only) | Take back one's own submission. |

`->whereUuid('employee')` on each address means `/employees/abc` is a 404 at once, before any query runs.

The route permission is only the first check. The rules that depend on the data (not your own change, identity needs `identity.review`, the file must be active) are in the actions, where they cannot be skipped by calling another address.

### 10.2 The queue: `ChangeSetController` (60 lines) and `ChangeSetResource` (82 lines)

`index()` (17–35) lists sets by status (pending by default), kind, file, "mine" and identity flag. Pending sets come oldest first, because the oldest has waited longest; decided ones newest first (line 30). `approve`, `reject` and `withdraw` (44–59) each call one method of `DecideChangeSet`.

The resource shows each item's old and new value with their words (52–60), and `can_decide` (51): may the signed-in user decide this set now? The app uses it to show or hide the buttons, and it asks the same `ReviewRights` the action asks, so the button and the rule cannot disagree.

> **Criticism 10.1:** the queue does not collect its list values first. `ChangeSetResource` calls `$labels->display()` value by value, and each new list id triggers its own query (5.2). A page of 25 additions, each with gender, job status and a few other lists, costs dozens of extra queries. The employees list does it right (9.1); the queue should `add()` every item's values before building the rows.

> **Criticism 10.2:** `can_decide` finds the answer by **catching an exception** (`allowed()`, 72–81): it runs the check and treats any error as "no". Any unexpected error inside, a database failure included, silently becomes "no button". A `canDecide()` that returns true or false, used by both the resource and the action, would be clearer.

### 10.3 `Console/GenerateDemoEmployeesCommand.php` (119 lines)

A development tool: it fills the database with 4,000 files and years of history in a few big SQL statements, to measure the queries at a real size (D-031).

| Lines | What it does |
| --- | --- |
| 22–26 | Refuses to run in production. |
| 30–36 | Needs one active staff account to act as the author. |
| 48–64 | One `INSERT ... SELECT ... FROM generate_series(1, 4000)`: the files, with names, numbers, units and dates made from the row number. |
| 68–82 | A monthly and a quarterly confirmation per file, for every month and quarter of the chosen years. |
| 84–95 | One change per monthly confirmation, and the review rows. |
| 98–102 | 200 waiting changes. |
| 105–106 | Recompute completeness; refresh the database's statistics (`ANALYZE`). |

> **Criticism 10.3:** the demo data breaks the module's own rule. Its files have no `create` change set (they appear from nowhere, with no history of their first values), and its 200 waiting changes have **no items**. Real data never looks like that, so measurements on it can mislead: a queue of empty changes is cheaper to show than a real one. Line 110's `$started ?? microtime(true)` is also dead code, since `$started` is always set.

## 11. Self-criticism, ranked

Explaining the module line by line found **3 real bugs**, each confirmed by a test or a measurement, and 12 weaker points. None loses approved data, and none bypasses the review or the identity lock. The core rules held up under the close reading: the stale check (7.3), the lock order (7.2), the four-eyes rule enforced twice (7.1, 2.2), the append-only history (2.2), and the three-layer identity lock (8).

| # | Severity | Finding | Where | Fix |
| --- | --- | --- | --- | --- |
| 1 | High | «الرقم الذاتي» `771` and `٧٧١` are accepted as two people (tested). | 5.1 | Add `'code'` to the digit conversion; check existing data for such pairs first; a test. |
| 2 | High | Days left on a contract and ages are one day or one year off on edge days: a contract ended yesterday shows 0 and the wrong warning (measured). Feeds the file, the forms, the export and the dashboard. | 9.3, 4.2, 9.5 | Compare dates as dates in the Damascus zone; tests for yesterday, today, tomorrow, the birthday. |
| 3 | Medium | Adding a file whose contract ends before it starts gives a 500 instead of the Arabic 422 (tested). | 6.1 | Call `ensureContractOrder()` in `create()`; a test. |
| 4 | Medium | A broken identity fingerprint, the worst event the module can detect, notifies nobody. | 8.2 | Notify every holder of `identity.review` in the application. |
| 5 | Medium | One completeness tick: 12,010 queries, 19.2 s, files locked meanwhile (measured on 4,000 files). | 3.4, 9.2 | Load unit levels and documents per chunk of 500, not per file. |
| 6 | Medium | Every reader sees all 125 fields, salary and health included. | 9.6 | A question for the owner first: should some roles see fewer fields? |
| 7 | Medium | The fingerprint depends on PHP's formatting, so a future formatting change would make every identity look broken. | 8.1 | Fingerprint the raw column values. |
| 8 | Low | A field removed from the catalogue would stay counted forever. | 3.1 | A `retired` flag on `field_definitions`. |
| 9 | Low | Limits written in two or three places, with no test tying them. | 2.2, 5.3 | One test comparing the catalogue with the table's columns and checks. |
| 10 | Low | Extra queries: the review queue looks up labels one by one; cycle status loads every confirmation ever. | 10.1, 9.4 | Collect labels first; two grouped queries. |
| 11 | Low | The movement and import doors skip or shorten checks the other doors make. | 6.2, 6.3 | Same checks, or a comment saying why not; list every missing field. |
| 12 | Low | Fragile choices: kind names written twice, rules chosen by the URL, `can_decide` by catching errors. | 7.1, 7.2, 10.2 | Use `kind->label()`; two request classes; a `canDecide()` returning true or false. |
| 13 | Low | Database rules weaker than they read: the pending-file check covers 3 columns; `note` not frozen; 119 fields have no database-level history guard; Records edits this module's check. | 2.1, 2.4, 2.5, 2.6 | Tighten or rename the checks; document the cross-module change here. |
| 14 | Low | The demo data has no creation history and empty waiting changes, so it measures an unreal shape. | 10.3 | Generate a `create` set per file and real items. |
| 15 | Low | Comments and docblocks out of date or inexact. | 3.2, 3.3, 4.1, 4.3, 5.4, 7.3, 9.1, 9.5 | Tidy in one pass; the API document improves with it. |

### What this says about how I worked

- **The bugs sit at the edges of the tests.** The 34 tests check the main paths well, but none tests an edge day, an Arabic-digit duplicate, or a create with bad contract dates. I wrote tests for what I designed, not for what a user might type.
- **Copies drift.** Findings 7, 9 and 12 are the same mistake: one fact written in two places. The catalogue was meant to be the single source; three things still bypass it.
- **Speed was measured late.** The import's slowness was found and fixed in Step 7.1; the same per-file pattern in the completeness recompute (finding 5) was there since Step 3 and nobody measured it until now.

Findings 1 to 3 are each a few lines of code plus a test, and together they are about an hour's work. Finding 1 needs one decision first: what to do with any duplicate personal numbers already stored.
