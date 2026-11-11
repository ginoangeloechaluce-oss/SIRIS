# SIRIS
Supply Inventory and Request Information System

## Project Overview

SIRIS is an academic client-server information system proposed
for the internal supply-request, inventory-monitoring, and
reporting workflow of the Philippine Statistics Authority -
Albay Provincial Statistical Office.

## Planned Architecture

- Presentation: Web browser using HTML, CSS, and JavaScript
- Application: PHP and Laravel with a custom REST API
- Database: MariaDB relational database
- Deployment: Docker Engine and Docker Compose
- Web server: Nginx

## Development Principles

- Use synthetic data for development, demonstration, and testing.
- Keep passwords, application secrets, and private keys out of Git.
- Enforce authorization and business rules on the server.
- Prevent client browsers from connecting directly to MariaDB.
- Record stock movements and preserve transaction history.

## Current Development Status

- Development environment established using WSL 2 and Ubuntu.
- Docker Engine and Docker Compose installed and verified.
- Git repository initialized and the initial commit completed.
- Laravel application scaffold generated in the backend directory.
- SIRIS-specific functionality has not yet been implemented.
- Docker Compose application services and the database schema
  are still to be configured.

## Academic and Deployment Notice

This project is being developed for MIS 215 - Client-Server
Computing at Bicol University Graduate School.

