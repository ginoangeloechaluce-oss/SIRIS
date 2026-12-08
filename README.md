# SIRIS
## Supply Inventory and Request Information System

SIRIS is an academic client-server information system prototype developed for MIS 215 – Client-Server Computing at Bicol University Graduate School. It is designed to support supply requests, inventory monitoring, stock movement recording, and reporting for the Philippine Statistics Authority – Albay Provincial Statistical Office.

## 1. System Architecture

SIRIS uses a three-tier client-server architecture:

- **Presentation tier:** Web browser using HTML, CSS, and JavaScript.
- **Application tier:** PHP and Laravel, including API endpoints and server-side business rules.
- **Data tier:** MariaDB relational database.

The application is served through Nginx and PHP-FPM. Docker Compose manages the application, web server, and database services.

## 2. Technologies

- PHP and Laravel
- MariaDB
- HTML, CSS, and JavaScript
- Nginx
- Docker Engine and Docker Compose
- PHPUnit and Laravel feature tests
- k6 performance-testing scripts

## 3. Prerequisites

Install the following before setting up SIRIS:

- Docker Engine
- Docker Compose plugin
- Git
- A web browser

The application is developed and tested using Ubuntu under WSL 2. The supplied Dockerfile installs the PHP dependencies when the application image is built.

## 4. Configuration

Clone the repository and enter the project directory.

Copy the environment templates:

```bash
cp .env.example .env
cp backend/.env.example backend/.env
```

Edit the root `.env` file and replace the database password placeholders with unique values. Set `SIRIS_DEV_CUSTODIAN_PASSWORD` to a development password of at least 12 characters.

Keep actual credentials and private keys out of Git.

The root `.env` supplies variables used by Docker Compose. The backend `.env` supplies Laravel configuration, including the application key.

## 5. Start the Application

Build and start the services:

```bash
docker compose up --build -d
```

Generate the Laravel application key:

```bash
docker compose exec app php artisan key:generate
```

Run the database migrations:

```bash
docker compose exec app php artisan migrate --force
```

Create the initial system administrator:

```bash
docker compose exec app php artisan siris:bootstrap-admin
```

Follow the prompts to provide the administrator's name, email address, and password.

The bootstrap command is restricted to the local application environment and refuses to create an initial administrator if user records already exist.

## 6. Access

The supplied Docker Compose configuration exposes:

- HTTP on port 8080 by default
- HTTPS on port 443

Open the appropriate address for your machine and deployment configuration. The HTTPS configuration uses a locally supplied certificate; browsers may warn if the certificate is not trusted.

The configured IP address and certificate may need adjustment when running SIRIS on a different machine.

## 7. Development Custodian Account

For local development or testing, an inventory-custodian account can be created using the development seeder:

```bash
docker compose exec app php artisan db:seed --class=DevelopmentCustodianSeeder
```

The seeder requires `SIRIS_DEV_CUSTODIAN_PASSWORD` and is restricted to local or testing environments.

Use synthetic data for demonstrations and testing.

## 8. Testing

Run the Laravel test suite with:

```bash
docker compose exec app php artisan test
```

Performance-test scripts and previously collected results are maintained in the `performance-tests/` directory.

Test results depend on the test environment and workload; they should not be interpreted as guarantees of production performance.

## 9. Backup and Restore

Database backup and restore scripts are provided in the `scripts/` directory:

- `scripts/backup-siris-db.sh`
- `scripts/restore-siris-db.sh`

Review the scripts and their prerequisites before executing them. Keep backup files in a secure location and verify the intended database before performing a restore.

## 10. Security and Limitations

SIRIS is an academic prototype intended for demonstration and evaluation.

- Keep credentials and private keys out of version control.
- Use synthetic data for development and demonstrations.
- Do not expose a development deployment directly to the public internet.
- Review the configuration before using the application outside its intended local environment.

## 11. Academic Use

This project was developed for MIS 215 – Client-Server Computing at Bicol University Graduate School.
