# PlaySphere Admin

Admin system for the wellness articles of PlaySphere, made for the IMS566 group project.
It digitises the **Wellness Article Submission and Approval Process**: an Admin writes and submits an article,
a Super Admin approves it or returns it with a comment, and every step is recorded.

It is separate from the PlaySphere website and never uses the website's database.

## Main features

- Login, three roles, account management without public registration
- Articles with sources: create, view, edit, bin and restore, search, filters
- Submission, review queue, approval, return with comment, resubmission, full history
- Notifications inside the system
- Dashboard and four reports, PDF export of lists, articles and reports
- Categories, activity log, responsive layout

## Roles

| Role | May |
|---|---|
| Super Admin | everything: review and publish, all articles, accounts, whole activity log |
| Admin | write and submit own articles, correct returned ones, manage categories |
| Moderator | read submitted and published articles and reports |

Permissions are defined in `app/Enums/RoleName.php` and `app/Policies`.

## Technology

PHP 8.3 or newer, Laravel 13, MySQL 8, Bootstrap 5.3 (built with Vite), barryvdh/laravel-dompdf.
For setup also Composer 2 and Node.js 22. Tested in Google Chrome.

## Installation

1. Get the packages: `composer install` and `npm install`
2. Copy `.env.example` to `.env`, then run `php artisan key:generate`
3. Create the databases and an account that may use only these two:

   ```sql
   CREATE DATABASE playsphere_admin_dev CHARACTER SET utf8mb4;
   CREATE DATABASE playsphere_admin_test CHARACTER SET utf8mb4;
   CREATE USER 'playsphere_admin'@'localhost' IDENTIFIED BY '<your-password>';
   GRANT ALL ON playsphere_admin_dev.* TO 'playsphere_admin'@'localhost';
   GRANT ALL ON playsphere_admin_test.* TO 'playsphere_admin'@'localhost';
   ```

4. Enter `DB_PASSWORD=<your-password>` in `.env`. The program refuses any other database name.
5. Optional: enter a password of your own at `SAMPLE_ADMIN_PASSWORD` to get one sample account per role
   (`superadmin@example.test`, `admin@example.test`, `moderator@example.test`). Only for demonstrations.
6. Create the tables, nine articles and the sample accounts: `php artisan migrate --seed`
7. Build the styles: `npm run build`
8. Create your own Super Admin: `php artisan admin:create-super`

## Run

`php artisan serve`, then open http://localhost:8000

## Tests

`php artisan test` uses only `playsphere_admin_test`, in tables of its own (prefix `t_`), and undoes its changes.
Commands that empty a database are switched off in this project.

## Structure

| Folder | Content |
|---|---|
| `app/Services/ArticleWorkflow.php` | the approval process, the only place that changes an article's status |
| `app/Services` | reports, PDF, filters, activity log, accounts |
| `app/Http/Controllers`, `app/Http/Requests` | pages and input checks |
| `database/migrations`, `database/seeders` | tables and starting data |
| `resources/views` | Blade pages |
| `tests/Feature` | automated tests |

Never upload `.env`, database backups or generated PDFs. `.gitignore` already leaves them out.
