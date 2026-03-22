# Technology Stack

## Core Framework

- **Laravel 13.x** (PHP 8.3+)
- **MySQL 8.0** — primary data store
- **Redis 7.x** — LRU cache (512MB, allkeys-lru policy)
- **Laravel Sanctum** — API authentication

## Development Tools

- **Docker Compose** — local environment (app, nginx, mysql, redis, swagger-ui)
- **Laravel Pint** — code formatting (Laravel preset with alpha-sorted imports)
- **PHPStan** — static analysis (level 6)
- **PHPUnit** — testing framework
- **Swagger UI** — API documentation at port 8080

## Frontend Build

- **Vite 8.x** — asset bundling
- **Tailwind CSS 4.x** — styling
- **Laravel Vite Plugin** — integration

## Common Commands

### Docker Operations

```bash
make up              # Start all containers
make down            # Stop all containers
make restart         # Restart containers
make build           # Rebuild containers (no cache)
make shell           # Open bash in app container
make logs            # Follow app logs
```

### Database

```bash
make migrate         # Run migrations
make migrate-fresh   # Fresh migrations with seed
make seed            # Run seeders
make tinker          # Open Laravel Tinker REPL
```

### Code Quality

```bash
make lint            # Run Laravel Pint formatter
make analyse         # Run PHPStan static analysis
make test            # Run PHPUnit tests
```

### Development

```bash
composer setup       # Initial project setup
composer dev         # Start dev server with queue, logs, and vite
composer test        # Run test suite
make routes          # List all API routes
```

## Package Management

- **Composer** — PHP dependencies
- **npm** — JavaScript dependencies

## Key Libraries

- `darkaonline/l5-swagger` — OpenAPI documentation generation
- `predis/predis` — Redis client for PHP
- `laravel/pail` — log viewer
- `mockery/mockery` — test mocking
