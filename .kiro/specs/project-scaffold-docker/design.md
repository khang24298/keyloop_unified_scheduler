# Design Document: Project Scaffold & Docker

## Overview

This design establishes a reproducible Docker-based development environment for the Keyloop Unified Service Scheduler. The system consists of four containerized services (Laravel app, Nginx, MySQL 8.0, Redis 7.x) orchestrated via docker-compose with health checks, persistent volumes, and developer-friendly Makefile commands. This foundation ensures all team members work with identical infrastructure, eliminating "works on my machine" issues and providing a production-like local environment.

## Architecture

```mermaid
graph TB
    subgraph "Docker Network: scheduler_net"
        nginx[Nginx 1.25<br/>Port 8000:80]
        app[PHP 8.3 FPM<br/>Laravel 13.x]
        mysql[MySQL 8.0<br/>Port 3306]
        redis[Redis 7.x<br/>Port 6379]
        swagger[Swagger UI<br/>Port 8080]
    end

    client[Developer/Client] -->|HTTP| nginx
    nginx -->|FastCGI| app
    app -->|PDO| mysql
    app -->|Predis| redis
    swagger -->|Reads| docs[docs/openapi.yaml]

    mysql -.->|Health Check| mysql_health[mysqladmin ping]
    redis -.->|Health Check| redis_health[redis-cli ping]

    style nginx fill:#90EE90
    style app fill:#87CEEB
    style mysql fill:#FFB6C1
    style redis fill:#FFD700
    style swagger fill:#DDA0DD
```

````

## Container Startup Sequence

```mermaid
sequenceDiagram
    participant Dev as Developer
    participant Make as Makefile
    participant DC as docker-compose
    participant MySQL as MySQL Container
    participant Redis as Redis Container
    participant App as App Container
    participant Nginx as Nginx Container

    Dev->>Make: make up
    Make->>DC: docker-compose up -d

    DC->>MySQL: Start container
    MySQL->>MySQL: Initialize DB
    MySQL->>DC: Health check (mysqladmin ping)

    DC->>Redis: Start container
    Redis->>Redis: Load config
    Redis->>DC: Health check (redis-cli ping)

    Note over DC,App: Wait for dependencies
    DC->>App: Start container (depends_on: mysql, redis)
    App->>App: Install composer deps
    App->>App: Set permissions
    App->>DC: Ready

    DC->>Nginx: Start container (depends_on: app)
    Nginx->>Nginx: Load config
    Nginx->>DC: Ready

    DC-->>Make: All containers healthy
    Make-->>Dev: Environment ready
````

````

## Components and Interfaces

### Component 1: Application Container (PHP-FPM)

**Purpose**: Runs Laravel 13.x application with PHP 8.3 FPM, handles business logic and database interactions.

**Base Image**: `php:8.3-fpm-alpine`

**Interface**:
```php
// Container exposes PHP-FPM on port 9000
// Communicates with Nginx via FastCGI protocol
// Environment variables injected from .env
interface AppContainer {
    public function handleFastCGIRequest(Request $request): Response;
    public function connectToMySQL(string $host, int $port): PDO;
    public function connectToRedis(string $host, int $port): Redis;
}
````

**Responsibilities**:

- Execute PHP code via PHP-FPM
- Install and manage Composer dependencies
- Provide CLI access for artisan commands
- Maintain file permissions for storage and cache directories
- Enable required PHP extensions (pdo_mysql, redis, mbstring, bcmath, gd, opcache)

**Health Dependencies**:

- MySQL must be healthy before app starts
- Redis must be healthy before app starts

---

### Component 2: Nginx Container

**Purpose**: HTTP server and reverse proxy, routes requests to PHP-FPM and serves static assets.

**Base Image**: `nginx:1.25-alpine`

**Interface**:

```php
// Listens on port 80 (mapped to host 8000)
// Forwards PHP requests to app:9000 via FastCGI
interface NginxContainer {
    public function handleHTTPRequest(string $uri): Response;
    public function proxyToPHPFPM(string $scriptPath): FastCGIResponse;
    public function serveStaticFile(string $path): FileResponse;
}
```

**Responsibilities**:

- Accept HTTP requests on port 80
- Route PHP requests to app container via FastCGI
- Serve static assets from /var/www/html/public
- Apply security headers (X-Frame-Options, X-Content-Type-Options, X-XSS-Protection)
- Enable gzip compression for text/json/css/js

**Configuration**: `docker/nginx/default.conf`

---

### Component 3: MySQL Container

**Purpose**: Persistent relational database for application data.

**Base Image**: `mysql:8.0`

**Interface**:

```php
interface MySQLContainer {
    public function acceptConnection(string $user, string $password): Connection;
    public function executeQuery(string $sql): ResultSet;
    public function healthCheck(): bool; // mysqladmin ping
}
```

**Responsibilities**:

- Provide MySQL 8.0 database server
- Initialize `scheduler_db` database on first run
- Persist data to named volume `mysql_data`
- Respond to health checks every 10 seconds
- Apply custom configuration from `docker/mysql/my.cnf`

**Configuration**:

- Character set: utf8mb4
- Collation: utf8mb4_unicode_ci
- Timezone: UTC (+00:00)
- InnoDB buffer pool: 256M
- Max connections: 200

---

### Component 4: Redis Container

**Purpose**: In-memory cache and session store with LRU eviction policy.

**Base Image**: `redis:7-alpine`

**Interface**:

```php
interface RedisContainer {
    public function set(string $key, mixed $value, int $ttl): bool;
    public function get(string $key): mixed;
    public function del(string $key): int;
    public function flushTag(string $tag): int;
    public function healthCheck(): string; // redis-cli ping → PONG
}
```

**Responsibilities**:

- Provide Redis 7.x server
- Enforce 512MB memory limit with allkeys-lru eviction
- Disable persistence (no RDB snapshots, no AOF)
- Respond to health checks every 10 seconds
- Persist data to named volume `redis_data` (for restart resilience)

**Configuration**:

- Max memory: 512mb
- Eviction policy: allkeys-lru
- Persistence: disabled (save "", appendonly no)

---

### Component 5: Swagger UI Container

**Purpose**: Serve interactive OpenAPI documentation for API testing.

**Base Image**: `swaggerapi/swagger-ui:latest`

**Interface**:

```php
interface SwaggerContainer {
    public function serveUI(): HTMLResponse;
    public function loadSpec(string $path): OpenAPISpec;
}
```

**Responsibilities**:

- Serve Swagger UI on port 8080
- Load OpenAPI spec from `docs/openapi.yaml`
- Provide interactive API testing interface

---

## Data Models

### Docker Compose Service Definition

```yaml
services:
    app:
        build: { context: ., dockerfile: Dockerfile }
        container_name: scheduler_app
        restart: unless-stopped
        working_dir: /var/www/html
        volumes:
            - .:/var/www/html
            - /var/www/html/vendor # Anonymous volume for vendor
        environment:
            APP_ENV: local
            APP_DEBUG: "true"
        depends_on:
            mysql: { condition: service_healthy }
            redis: { condition: service_healthy }
        networks: [scheduler_net]
```

**Validation Rules**:

- `depends_on` must specify `condition: service_healthy` for mysql and redis
- `volumes` must include anonymous volume for vendor directory
- `restart` must be `unless-stopped` for resilience

---

### Dockerfile Multi-Stage Structure

```dockerfile
FROM php:8.3-fpm-alpine

# Stage 1: Install system dependencies
RUN apk add --no-cache git curl bash libpng-dev libxml2-dev zip unzip oniguruma-dev linux-headers $PHPIZE_DEPS

# Stage 2: Install PHP extensions
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

# Stage 3: Install Composer
COPY --from=composer:2.7 /usr/bin/composer /usr/bin/composer

# Stage 4: Configure OPcache
RUN echo "opcache.enable=1" >> /usr/local/etc/php/conf.d/opcache.ini

# Stage 5: Copy application and install dependencies
WORKDIR /var/www/html
COPY . .
RUN composer install --no-dev --optimize-autoloader --no-interaction --quiet

# Stage 6: Set permissions
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 9000
CMD ["php-fpm"]
```

**Validation Rules**:

- Base image must be `php:8.3-fpm-alpine`
- All PHP extensions must be installed in single RUN command
- Build dependencies ($PHPIZE_DEPS) must be removed after pecl install
- Composer must use `--no-dev --optimize-autoloader` flags
- Storage and cache directories must be owned by www-data

---

## Makefile Command Specifications

### Command: `make up`

**Preconditions**:

- Docker daemon is running
- docker-compose.yml exists in project root
- .env file exists (or .env.example can be copied)

**Postconditions**:

- All 4 containers (app, nginx, mysql, redis) are running
- MySQL health check passes
- Redis health check passes
- Nginx accessible on http://localhost:8000
- Swagger UI accessible on http://localhost:8080

**Implementation**:

```makefile
up:
	docker-compose up -d
```

**Loop Invariants**: N/A (single command execution)

---

### Command: `make down`

**Preconditions**:

- Containers are running or stopped

**Postconditions**:

- All containers stopped and removed
- Network removed
- Volumes persist (not removed)

**Implementation**:

```makefile
down:
	docker-compose down
```

---

### Command: `make shell`

**Preconditions**:

- App container is running

**Postconditions**:

- Interactive bash shell opened in app container
- Working directory is /var/www/html
- User can execute artisan commands

**Implementation**:

```makefile
shell:
	docker-compose exec app bash
```

---

### Command: `make migrate-fresh`

**Preconditions**:

- App container is running
- MySQL container is healthy
- Database credentials in .env are correct

**Postconditions**:

- All tables dropped
- All migrations run
- Seeders executed
- Database contains test data

**Implementation**:

```makefile
migrate-fresh:
	docker-compose exec app php artisan migrate:fresh --seed
```

---

## Low-Level Implementation Details

### Dockerfile Optimization Strategy

**Build Layer Caching**:

1. System dependencies layer (rarely changes)
2. PHP extensions layer (rarely changes)
3. Composer binary layer (rarely changes)
4. OPcache config layer (rarely changes)
5. Application code layer (changes frequently)
6. Composer install layer (changes when composer.json changes)
7. Permissions layer (final step)

**Why This Order**:

- Layers that change less frequently are placed earlier
- Docker reuses cached layers when possible
- Application code changes don't invalidate system dependency layers
- Composer install only re-runs when composer.json/composer.lock changes

---

### Docker Compose Health Check Configuration

**MySQL Health Check**:

```yaml
healthcheck:
    test:
        [
            "CMD",
            "mysqladmin",
            "ping",
            "-h",
            "localhost",
            "-u",
            "root",
            "-proot_secret",
        ]
    interval: 10s
    timeout: 5s
    retries: 5
```

**Behavior**:

- Runs `mysqladmin ping` every 10 seconds
- Waits up to 5 seconds for response
- Retries 5 times before marking unhealthy
- Total startup grace period: 50 seconds (10s × 5 retries)

**Redis Health Check**:

```yaml
healthcheck:
    test: ["CMD", "redis-cli", "ping"]
    interval: 10s
    timeout: 5s
    retries: 5
```

**Behavior**:

- Runs `redis-cli ping` every 10 seconds
- Expects "PONG" response
- Same retry logic as MySQL

---

### Volume Mount Strategy

**Application Code Volume**:

```yaml
volumes:
    - .:/var/www/html # Bind mount for live code editing
    - /var/www/html/vendor # Anonymous volume to prevent host override
```

**Why Anonymous Volume for vendor/**:

- Prevents host's vendor directory from overriding container's vendor
- Container's vendor directory (built during image creation) takes precedence
- Avoids platform-specific binary issues (macOS vs Linux)
- Improves performance on macOS/Windows (no cross-platform file sync for vendor)

**Named Volumes**:

```yaml
volumes:
    mysql_data:
        driver: local
    redis_data:
        driver: local
```

**Persistence Behavior**:

- Data survives `docker-compose down`
- Data removed only with `docker-compose down -v`
- Each developer has isolated data on their machine

---

### Environment Variable Injection

**docker-compose.yml**:

```yaml
environment:
    APP_ENV: local
    APP_DEBUG: "true"
```

**Laravel .env File**:

```env
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=scheduler_db
DB_USERNAME=scheduler
DB_PASSWORD=scheduler_secret

REDIS_HOST=redis
REDIS_PORT=6379
```

**Resolution Order**:

1. docker-compose.yml `environment` section (highest priority)
2. .env file in project root
3. .env.example (fallback if .env missing)

**Service Discovery**:

- Containers reference each other by service name (e.g., `DB_HOST=mysql`)
- Docker's internal DNS resolves service names to container IPs
- No hardcoded IPs required

---

## Nginx Configuration Details

### FastCGI Proxy Configuration

```nginx
location ~ \.php$ {
    fastcgi_pass   app:9000;
    fastcgi_index  index.php;
    fastcgi_param  SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    include        fastcgi_params;
    fastcgi_read_timeout 60;
}
```

**Key Parameters**:

- `fastcgi_pass app:9000`: Routes to PHP-FPM container on port 9000
- `$realpath_root`: Resolves symlinks to actual file path
- `fastcgi_read_timeout 60`: Allows up to 60s for PHP script execution

### Laravel Routing

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

**Behavior**:

1. Try to serve file directly ($uri)
2. Try to serve as directory ($uri/)
3. Fallback to index.php with query string (Laravel router)

---

## MySQL Configuration Details

### InnoDB Tuning

```ini
innodb_buffer_pool_size        = 256M
innodb_log_file_size           = 64M
innodb_flush_method            = O_DIRECT
innodb_flush_log_at_trx_commit = 1
```

**Rationale**:

- `buffer_pool_size 256M`: Caches frequently accessed data in memory
- `log_file_size 64M`: Balances write performance and crash recovery time
- `flush_method O_DIRECT`: Bypasses OS cache for better control
- `flush_log_at_trx_commit 1`: Full ACID compliance (durability guaranteed)

### Character Set Configuration

```ini
character-set-server  = utf8mb4
collation-server      = utf8mb4_unicode_ci
default-time-zone     = '+00:00'
```

**Rationale**:

- `utf8mb4`: Supports full Unicode including emojis
- `utf8mb4_unicode_ci`: Case-insensitive Unicode collation
- `+00:00`: All timestamps stored in UTC

---

## Redis Configuration Details

### Memory Management

```bash
redis-server \
  --maxmemory 512mb \
  --maxmemory-policy allkeys-lru \
  --save "" \
  --appendonly no
```

**Rationale**:

- `maxmemory 512mb`: Hard limit prevents OOM on host
- `allkeys-lru`: Evicts least recently used keys when memory full
- `save ""`: Disables RDB snapshots (cache data is ephemeral)
- `appendonly no`: Disables AOF (no persistence needed for cache)

**Why No Persistence**:

- Cache data can be regenerated from MySQL
- Faster startup (no AOF/RDB loading)
- Reduced disk I/O
- Simpler backup strategy (only MySQL needs backup)

---

## Example Usage

### Initial Setup

```bash
# Clone repository
git clone <repo-url>
cd keyloop-scheduler

# Copy environment file
cp .env.example .env

# Start all containers
make up

# Wait for health checks (check status)
docker-compose ps

# Run migrations and seeders
make migrate-fresh

# Verify Laravel installation
docker-compose exec app php artisan --version
# Expected: Laravel Framework 13.x

# Verify PHP version
docker-compose exec app php --version
# Expected: PHP 8.3.x

# Open shell in app container
make shell
```

### Daily Development Workflow

```bash
# Start environment
make up

# Run migrations
make migrate

# Access application
curl http://localhost:8000/api/v1/health

# View logs
make logs

# Run tests
make test

# Stop environment
make down
```

### Health Check Verification

```bash
# Check all container status
docker-compose ps
# All should show "healthy" or "running"

# MySQL health check
docker-compose exec mysql mysqladmin ping -h localhost -u root -proot_secret
# Expected: mysqld is alive

# Redis health check
docker-compose exec redis redis-cli ping
# Expected: PONG

# Redis LRU policy verification
docker-compose exec redis redis-cli config get maxmemory-policy
# Expected: allkeys-lru
```

---

## Correctness Properties

### Property 1: Container Dependency Resolution

**Statement**: ∀ container c ∈ {app, nginx}, if c.depends_on includes service s, then s must reach healthy state before c starts.

**Verification**:

- MySQL health check must pass before app container starts
- Redis health check must pass before app container starts
- App container must be running before nginx container starts

**Test**: Start fresh environment with `make up`, verify startup order in logs.

---

### Property 2: Volume Persistence

**Statement**: ∀ data d written to mysql_data or redis_data volumes, d persists across `docker-compose down` and `docker-compose up` cycles.

**Verification**:

- Create database record
- Run `make down`
- Run `make up`
- Verify record still exists

**Test**: Insert test row, restart containers, query row.

---

### Property 3: Service Discovery

**Statement**: ∀ service s ∈ {mysql, redis, app}, s is resolvable by DNS name within scheduler_net network.

**Verification**:

- App container can connect to `mysql:3306`
- App container can connect to `redis:6379`
- Nginx container can connect to `app:9000`

**Test**: `docker-compose exec app ping mysql` succeeds.

---

### Property 4: Health Check Convergence

**Statement**: ∀ healthy service s, s.healthcheck succeeds within 50 seconds of container start (5 retries × 10s interval).

**Verification**:

- MySQL responds to `mysqladmin ping` within 50s
- Redis responds to `redis-cli ping` within 50s

**Test**: `docker-compose up -d && sleep 60 && docker-compose ps` shows all healthy.

---

### Property 5: Port Mapping Isolation

**Statement**: ∀ exposed port p, p is accessible from host but not from external network (unless explicitly configured).

**Verification**:

- `curl http://localhost:8000` succeeds from host
- `curl http://<host-ip>:8000` fails from external network (default Docker bridge)

**Test**: Access from host succeeds, access from another machine fails.

---

## Error Handling

### Error Scenario 1: MySQL Connection Failure

**Condition**: MySQL container is unhealthy or not running when app container tries to connect.

**Response**:

- App container waits for MySQL health check to pass (depends_on condition)
- If MySQL never becomes healthy, app container does not start
- docker-compose logs show "waiting for mysql to be healthy"

**Recovery**:

- Check MySQL logs: `docker-compose logs mysql`
- Verify MySQL credentials in .env match docker-compose.yml
- Restart MySQL: `docker-compose restart mysql`

---

### Error Scenario 2: Port Conflict

**Condition**: Host port 8000, 3306, 6379, or 8080 is already in use.

**Response**:

- docker-compose up fails with "port is already allocated" error
- No containers start

**Recovery**:

- Identify process using port: `lsof -i :8000` (macOS/Linux) or `netstat -ano | findstr :8000` (Windows)
- Kill conflicting process or change port mapping in docker-compose.yml
- Retry `make up`

---

### Error Scenario 3: Composer Install Failure

**Condition**: composer install fails during Docker image build (network issue, invalid composer.json).

**Response**:

- Docker build fails with exit code 1
- Image is not created
- Previous image (if exists) remains unchanged

**Recovery**:

- Check composer.json syntax
- Verify network connectivity
- Retry build: `make build`
- If persistent, use `composer install --no-scripts` to skip post-install scripts

---

### Error Scenario 4: Permission Denied on storage/

**Condition**: storage/ or bootstrap/cache/ directories are not writable by www-data user.

**Response**:

- Laravel throws "Permission denied" exception when writing logs or cache
- HTTP 500 error on first request

**Recovery**:

- Fix permissions: `docker-compose exec app chown -R www-data:www-data storage bootstrap/cache`
- Or rebuild image: `make build` (Dockerfile sets permissions)

---

### Error Scenario 5: Health Check Timeout

**Condition**: MySQL or Redis takes longer than 50 seconds to become healthy.

**Response**:

- App container remains in "waiting" state
- docker-compose ps shows mysql or redis as "starting" or "unhealthy"

**Recovery**:

- Increase health check retries in docker-compose.yml
- Check resource constraints (CPU, memory)
- Inspect logs: `docker-compose logs mysql` or `docker-compose logs redis`

---

## Testing Strategy

### Unit Testing Approach

**Dockerfile Validation**:

- Verify all required PHP extensions are installed
- Verify Composer version is 2.7
- Verify www-data owns storage and cache directories

**Test Method**: Build image and run `docker run --rm <image> php -m` to list modules.

---

### Integration Testing Approach

**Container Orchestration**:

- Verify all 4 containers start successfully
- Verify health checks pass within expected time
- Verify service discovery (app can reach mysql and redis)
- Verify Nginx can proxy to app container

**Test Method**: Run `make up`, wait 60s, run `docker-compose ps`, assert all healthy.

---

### End-to-End Testing Approach

**Full Stack Verification**:

- Start environment with `make up`
- Run migrations with `make migrate-fresh`
- Execute HTTP request to health endpoint
- Verify response contains `{ "status": "ok", "db": "ok", "cache": "ok" }`

**Test Method**: Automated script in `tests/e2e/docker_setup_test.sh`.

---

## Performance Considerations

**Docker Build Time**:

- Initial build: ~3-5 minutes (downloads base images, installs dependencies)
- Subsequent builds: ~30-60 seconds (layer caching)
- Optimization: Use multi-stage builds to minimize final image size

**Container Startup Time**:

- MySQL: ~10-15 seconds to healthy state
- Redis: ~2-3 seconds to healthy state
- App: ~5-10 seconds (waits for MySQL and Redis)
- Nginx: ~1-2 seconds
- Total: ~20-30 seconds for full stack

**Volume Performance**:

- Bind mounts on macOS/Windows: Slower due to file sync overhead
- Named volumes: Native performance (data stored in Docker VM)
- Anonymous vendor volume: Prevents slow bind mount for dependencies

---

## Security Considerations

**Container Isolation**:

- All containers run in isolated scheduler_net network
- No containers run with `--privileged` flag
- No host network mode used

**Secrets Management**:

- Database passwords in .env file (not committed to git)
- .env.example provides template without sensitive values
- Production: Use Docker secrets or external secret management

**Image Security**:

- Alpine-based images (smaller attack surface)
- Build dependencies removed after installation (apk del $PHPIZE_DEPS)
- No root user in final container (www-data)

**Network Security**:

- Only necessary ports exposed to host (8000, 3306, 6379, 8080)
- Internal communication uses Docker network (no external exposure)
- Nginx applies security headers (X-Frame-Options, X-Content-Type-Options)

---

## Dependencies

**External Dependencies**:

- Docker Engine 20.10+ (container runtime)
- docker-compose 2.0+ (orchestration tool)
- Make (command runner)

**Base Images**:

- php:8.3-fpm-alpine (official PHP image)
- nginx:1.25-alpine (official Nginx image)
- mysql:8.0 (official MySQL image)
- redis:7-alpine (official Redis image)
- composer:2.7 (official Composer image)
- swaggerapi/swagger-ui:latest (official Swagger UI image)

**PHP Extensions**:

- pdo_mysql (database connectivity)
- redis (cache connectivity)
- mbstring (string handling)
- bcmath (arbitrary precision math)
- gd (image processing)
- opcache (bytecode caching)
- exif (image metadata)
- pcntl (process control)

**System Packages** (Alpine):

- git (version control)
- curl (HTTP client)
- bash (shell)
- libpng-dev (PNG support for gd)
- libxml2-dev (XML support)
- zip/unzip (archive handling)
- oniguruma-dev (regex support for mbstring)
