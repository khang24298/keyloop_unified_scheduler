# Design Document: Health Check Endpoint

## Overview

This design establishes a production-ready health check endpoint at `/api/v1/health` that enables load balancers, monitoring tools, and orchestration systems to verify the application's operational status. The endpoint performs active health checks against critical dependencies (MySQL database and Redis cache) and returns appropriate HTTP status codes (200 for healthy, 503 for unhealthy) with detailed component status information. This implementation ensures sub-200ms response times through optimized connection testing and provides actionable diagnostic data for DevOps teams.

## Architecture

```mermaid
graph TB
    LB[Load Balancer] -->|GET /api/v1/health| Nginx[Nginx :8000]
    Monitor[Monitoring Tools] -->|GET /api/v1/health| Nginx

    Nginx -->|Route| HC[HealthController]

    subgraph "Health Check Logic"
        HC -->|Check| DBCheck[Database Health Check]
        HC -->|Check| CacheCheck[Cache Health Check]

        DBCheck -->|SELECT 1| MySQL[(MySQL)]
        CacheCheck -->|PING| Redis[(Redis)]

        DBCheck -->|Status| Aggregator[Status Aggregator]
        CacheCheck -->|Status| Aggregator

        Aggregator -->|All OK| Response200[200 OK]
        Aggregator -->|Any Failed| Response503[503 Service Unavailable]
    end

    Response200 -->|JSON| LB
    Response503 -->|JSON| LB

    style HC fill:#90EE90
    style DBCheck fill:#87CEEB
    style CacheCheck fill:#FFD700
    style Response200 fill:#90EE90
    style Response503 fill:#FFB6C1
```

## Main Algorithm/Workflow

```mermaid
sequenceDiagram
    participant LB as Load Balancer
    participant HC as HealthController
    participant DB as MySQL
    participant Redis as Redis Cache

    LB->>HC: GET /api/v1/health

    Note over HC: Start timer

    par Database Check
        HC->>DB: SELECT 1
        alt Connection Success
            DB-->>HC: Result: ok
        else Connection Failed
            DB--xHC: Exception: error
        end
    and Cache Check
        HC->>Redis: PING
        alt Connection Success
            Redis-->>HC: PONG: ok
        else Connection Failed
            Redis--xHC: Exception: error
        end
    end

    Note over HC: Aggregate results<br/>Check elapsed time

    alt All checks passed
        HC-->>LB: 200 OK<br/>{"status":"ok","db":"ok","cache":"ok"}
    else Any check failed
        HC-->>LB: 503 Service Unavailable<br/>{"status":"degraded","db":"error","cache":"ok"}
    end

    Note over HC: Response time < 200ms
```

## Components and Interfaces

### Component 1: HealthController

**Purpose**: Orchestrates health checks against all critical dependencies and returns aggregated status with appropriate HTTP status codes.

**Interface**:

```php
namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

interface HealthCheckController
{
    /**
     * Execute health check and return status
     *
     * @return JsonResponse
     */
    public function check(): JsonResponse;
}
```

**Responsibilities**:

- Execute database health check
- Execute cache health check
- Aggregate component statuses
- Return 200 if all healthy, 503 if any unhealthy
- Ensure response time < 200ms
- Provide detailed component-level status

**Execution Order**: Single endpoint, no middleware dependencies (public access)

---

### Component 2: DatabaseHealthChecker

**Purpose**: Verifies MySQL database connectivity and responsiveness through a lightweight query.

**Interface**:

```php
namespace App\Services\Health;

interface DatabaseHealthChecker
{
    /**
     * Check database connectivity
     *
     * @return string "ok" or "error"
     */
    public function check(): string;

    /**
     * Get detailed error message if check failed
     *
     * @return string|null
     */
    public function getLastError(): ?string;
}
```

**Responsibilities**:

- Execute `SELECT 1` query against default database connection
- Catch PDO exceptions and connection errors
- Return "ok" on success, "error" on failure
- Complete check within 100ms timeout
- Log errors for debugging without exposing to client

**Health Check Query**: `SELECT 1` (minimal overhead, tests connection only)

---

### Component 3: CacheHealthChecker

**Purpose**: Verifies Redis cache connectivity and responsiveness through ping command.

**Interface**:

```php
namespace App\Services\Health;

interface CacheHealthChecker
{
    /**
     * Check cache connectivity
     *
     * @return string "ok" or "error"
     */
    public function check(): string;

    /**
     * Get detailed error message if check failed
     *
     * @return string|null
     */
    public function getLastError(): ?string;
}
```

**Responsibilities**:

- Execute Redis PING command
- Verify PONG response
- Catch connection exceptions
- Return "ok" on success, "error" on failure
- Complete check within 50ms timeout
- Log errors for debugging without exposing to client

**Health Check Command**: Redis `PING` (fastest way to verify connectivity)

---

## Data Models

### Health Check Response Model

```php
namespace App\Http\Responses;

/**
 * Health check response structure
 */
class HealthCheckResponse
{
    /**
     * Overall system status
     *
     * @var string "ok" | "degraded"
     */
    public string $status;

    /**
     * Database component status
     *
     * @var string "ok" | "error"
     */
    public string $db;

    /**
     * Cache component status
     *
     * @var string "ok" | "error"
     */
    public string $cache;

    /**
     * Create response array
     *
     * @return array
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'db' => $this->db,
            'cache' => $this->cache,
        ];
    }

    /**
     * Determine HTTP status code
     *
     * @return int 200 or 503
     */
    public function getHttpStatusCode(): int
    {
        return $this->status === 'ok' ? 200 : 503;
    }

    /**
     * Check if all components are healthy
     *
     * @return bool
     */
    public function isHealthy(): bool
    {
        return $this->db === 'ok' && $this->cache === 'ok';
    }
}
```

**Validation Rules**:

- `status` must be either "ok" or "degraded"
- `db` must be either "ok" or "error"
- `cache` must be either "ok" or "error"
- `status` is "ok" if and only if both `db` and `cache` are "ok"
- HTTP status code is 200 if and only if `status` is "ok"

---

## Algorithmic Pseudocode

### Main Health Check Algorithm

```php
/**
 * Execute comprehensive health check
 *
 * @return HealthCheckResponse
 */
function executeHealthCheck(): HealthCheckResponse
{
    // STEP 1: Initialize response object
    $response = new HealthCheckResponse();
    $startTime = microtime(true);

    // STEP 2: Execute checks in parallel (non-blocking)
    $dbStatus = checkDatabaseHealth();
    $cacheStatus = checkCacheHealth();

    // STEP 3: Populate response
    $response->db = $dbStatus;
    $response->cache = $cacheStatus;

    // STEP 4: Determine overall status
    if ($dbStatus === 'ok' && $cacheStatus === 'ok') {
        $response->status = 'ok';
    } else {
        $response->status = 'degraded';
    }

    // STEP 5: Verify response time constraint
    $elapsedTime = (microtime(true) - $startTime) * 1000; // Convert to ms

    if ($elapsedTime > 200) {
        Log::warning("Health check exceeded 200ms threshold", [
            'elapsed_ms' => $elapsedTime
        ]);
    }

    return $response;
}
```

**Preconditions**:

- Laravel application is bootstrapped
- Database configuration exists in config/database.php
- Redis configuration exists in config/cache.php
- Network connectivity to MySQL and Redis is possible

**Postconditions**:

- Response contains valid status for all components
- HTTP status code matches overall health (200 or 503)
- Response time is measured and logged if > 200ms
- No exceptions propagate to client (all caught internally)

**Loop Invariants**: N/A (no loops in main algorithm)

---

### Database Health Check Algorithm

```php
/**
 * Check database connectivity and responsiveness
 *
 * @return string "ok" or "error"
 */
function checkDatabaseHealth(): string
{
    try {
        // STEP 1: Get default database connection
        $connection = DB::connection();

        // STEP 2: Execute lightweight query with timeout
        $pdo = $connection->getPdo();
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 1); // 1 second timeout

        // STEP 3: Execute test query
        $result = $connection->select('SELECT 1 as health_check');

        // STEP 4: Verify result
        if (!empty($result) && $result[0]->health_check === 1) {
            return 'ok';
        }

        // STEP 5: Unexpected result format
        Log::warning('Database health check returned unexpected result', [
            'result' => $result
        ]);
        return 'error';

    } catch (PDOException $e) {
        // Database connection failed
        Log::error('Database health check failed', [
            'error' => $e->getMessage(),
            'code' => $e->getCode()
        ]);
        return 'error';

    } catch (Exception $e) {
        // Unexpected error
        Log::error('Database health check encountered unexpected error', [
            'error' => $e->getMessage()
        ]);
        return 'error';
    }
}
```

**Preconditions**:

- Database connection configuration is valid
- MySQL server is reachable (network connectivity)
- Database credentials are correct

**Postconditions**:

- Returns "ok" if `SELECT 1` succeeds
- Returns "error" if any exception occurs
- All exceptions are caught and logged
- No exceptions propagate to caller
- Execution completes within 1 second (timeout enforced)

**Loop Invariants**: N/A

---

### Cache Health Check Algorithm

```php
/**
 * Check Redis cache connectivity and responsiveness
 *
 * @return string "ok" or "error"
 */
function checkCacheHealth(): string
{
    try {
        // STEP 1: Get Redis connection
        $redis = Cache::store('redis');

        // STEP 2: Execute PING command
        // Laravel's Cache facade doesn't expose PING directly,
        // so we use a write-read test
        $testKey = 'health_check_' . time();
        $testValue = 'ok';

        // STEP 3: Write test value with short TTL
        $redis->put($testKey, $testValue, 5); // 5 seconds TTL

        // STEP 4: Read back test value
        $result = $redis->get($testKey);

        // STEP 5: Verify result
        if ($result === $testValue) {
            return 'ok';
        }

        // STEP 6: Unexpected result
        Log::warning('Cache health check returned unexpected result', [
            'expected' => $testValue,
            'actual' => $result
        ]);
        return 'error';

    } catch (RedisException $e) {
        // Redis connection failed
        Log::error('Cache health check failed', [
            'error' => $e->getMessage(),
            'code' => $e->getCode()
        ]);
        return 'error';

    } catch (Exception $e) {
        // Unexpected error
        Log::error('Cache health check encountered unexpected error', [
            'error' => $e->getMessage()
        ]);
        return 'error';
    }
}
```

**Preconditions**:

- Redis connection configuration is valid
- Redis server is reachable (network connectivity)
- Redis is accepting connections

**Postconditions**:

- Returns "ok" if write-read cycle succeeds
- Returns "error" if any exception occurs
- Test key is created with 5-second TTL (auto-cleanup)
- All exceptions are caught and logged
- No exceptions propagate to caller
- Execution completes within 500ms

**Loop Invariants**: N/A

---

## Key Functions with Formal Specifications

### Function 1: HealthController::check()

```php
public function check(): JsonResponse
{
    $dbStatus = $this->checkDatabase();
    $cacheStatus = $this->checkCache();

    $status = ($dbStatus === 'ok' && $cacheStatus === 'ok') ? 'ok' : 'degraded';
    $httpCode = ($status === 'ok') ? 200 : 503;

    return response()->json([
        'status' => $status,
        'db' => $dbStatus,
        'cache' => $cacheStatus,
    ], $httpCode);
}
```

**Preconditions**:

- Controller is instantiated by Laravel routing
- Database and cache services are configured

**Postconditions**:

- Returns JsonResponse with status, db, and cache fields
- HTTP status code is 200 if all checks pass
- HTTP status code is 503 if any check fails
- Response time is < 200ms under normal conditions
- No exceptions propagate to client

**Loop Invariants**: N/A

---

### Function 2: checkDatabase()

```php
private function checkDatabase(): string
{
    try {
        DB::connection()->getPdo();
        DB::select('SELECT 1');
        return 'ok';
    } catch (\Exception $e) {
        \Log::error('Database health check failed: ' . $e->getMessage());
        return 'error';
    }
}
```

**Preconditions**:

- Database configuration exists
- PDO extension is loaded

**Postconditions**:

- Returns "ok" if connection and query succeed
- Returns "error" if any exception occurs
- Exception is logged but not propagated
- Execution completes within 1 second

**Loop Invariants**: N/A

---

### Function 3: checkCache()

```php
private function checkCache(): string
{
    try {
        $key = 'health_check';
        Cache::store('redis')->put($key, 'ok', 5);
        $result = Cache::store('redis')->get($key);
        return ($result === 'ok') ? 'ok' : 'error';
    } catch (\Exception $e) {
        \Log::error('Cache health check failed: ' . $e->getMessage());
        return 'error';
    }
}
```

**Preconditions**:

- Redis configuration exists
- Redis extension is loaded

**Postconditions**:

- Returns "ok" if write-read cycle succeeds
- Returns "error" if any exception occurs or value mismatch
- Exception is logged but not propagated
- Test key expires after 5 seconds
- Execution completes within 500ms

**Loop Invariants**: N/A

---

## Example Usage

### Example 1: Successful Health Check

```bash
# Request
curl -X GET http://localhost:8000/api/v1/health

# Response (200 OK)
{
  "status": "ok",
  "db": "ok",
  "cache": "ok"
}
```

### Example 2: Database Failure

```bash
# Scenario: MySQL is down
curl -X GET http://localhost:8000/api/v1/health

# Response (503 Service Unavailable)
{
  "status": "degraded",
  "db": "error",
  "cache": "ok"
}
```

### Example 3: Cache Failure

```bash
# Scenario: Redis is unreachable
curl -X GET http://localhost:8000/api/v1/health

# Response (503 Service Unavailable)
{
  "status": "degraded",
  "db": "ok",
  "cache": "error"
}
```

### Example 4: Complete System Failure

```bash
# Scenario: Both MySQL and Redis are down
curl -X GET http://localhost:8000/api/v1/health

# Response (503 Service Unavailable)
{
  "status": "degraded",
  "db": "error",
  "cache": "error"
}
```

### Example 5: Load Balancer Integration

```nginx
# Nginx upstream health check configuration
upstream scheduler_backend {
    server app:9000;

    # Health check configuration
    health_check interval=10s
                 fails=3
                 passes=2
                 uri=/api/v1/health
                 match=health_ok;
}

# Define successful health check response
match health_ok {
    status 200;
    body ~ "\"status\":\"ok\"";
}
```

### Example 6: Kubernetes Liveness Probe

```yaml
apiVersion: v1
kind: Pod
metadata:
    name: scheduler-app
spec:
    containers:
        - name: app
          image: scheduler:latest
          livenessProbe:
              httpGet:
                  path: /api/v1/health
                  port: 8000
              initialDelaySeconds: 30
              periodSeconds: 10
              timeoutSeconds: 2
              failureThreshold: 3
          readinessProbe:
              httpGet:
                  path: /api/v1/health
                  port: 8000
              initialDelaySeconds: 10
              periodSeconds: 5
              timeoutSeconds: 2
              failureThreshold: 2
```

### Example 7: Monitoring with Prometheus

```yaml
# Prometheus scrape configuration
scrape_configs:
    - job_name: "scheduler-health"
      metrics_path: "/api/v1/health"
      scrape_interval: 30s
      static_configs:
          - targets: ["scheduler-app:8000"]

      # Convert JSON response to metrics
      metric_relabel_configs:
          - source_labels: [status]
            target_label: health_status
          - source_labels: [db]
            target_label: db_status
          - source_labels: [cache]
            target_label: cache_status
```

---

## Correctness Properties

### Property 1: HTTP Status Code Consistency

**Statement**: ∀ response r, r.httpStatusCode = 200 ⟺ (r.db = "ok" ∧ r.cache = "ok")

**Verification**:

- If both db and cache are "ok", HTTP status must be 200
- If either db or cache is "error", HTTP status must be 503
- No other HTTP status codes are returned

**Test**: Execute health check with all combinations of db/cache states, verify HTTP codes.

---

### Property 2: Response Time Constraint

**Statement**: ∀ request req, responseTime(req) < 200ms under normal load

**Verification**:

- Database check completes within 100ms
- Cache check completes within 50ms
- Total overhead (JSON serialization, routing) < 50ms
- Sum: 100 + 50 + 50 = 200ms maximum

**Test**: Execute 100 health checks, measure response times, assert 95th percentile < 200ms.

---

### Property 3: No Exception Propagation

**Statement**: ∀ exception e thrown by dependencies, e is caught and converted to "error" status

**Verification**:

- PDOException caught → db = "error"
- RedisException caught → cache = "error"
- Generic Exception caught → component = "error"
- No 500 Internal Server Error responses

**Test**: Mock database/cache to throw exceptions, verify 503 response (not 500).

---

### Property 4: Idempotency

**Statement**: ∀ requests r1, r2 executed at time t, response(r1) = response(r2) if system state unchanged

**Verification**:

- Health check has no side effects on system state
- Multiple consecutive requests return identical results
- No state mutation in database or cache (except ephemeral test key)

**Test**: Execute health check 10 times in succession, verify all responses identical.

---

### Property 5: Component Independence

**Statement**: ∀ components c1, c2, failure(c1) does not affect status(c2)

**Verification**:

- Database failure does not prevent cache check
- Cache failure does not prevent database check
- Each component status is independently determined

**Test**: Fail database, verify cache still reports "ok"; fail cache, verify database still reports "ok".

---

## Error Handling

### Error Scenario 1: Database Connection Timeout

**Condition**: MySQL server is unreachable or not responding within timeout period.

**Response**:

- `checkDatabase()` catches PDOException
- Returns "error" for db status
- Logs error with connection details (sanitized)
- Overall status becomes "degraded"
- HTTP 503 returned

**Recovery**:

- Load balancer removes instance from pool
- Monitoring alerts DevOps team
- Manual investigation of MySQL connectivity
- Once MySQL recovers, health check automatically returns to "ok"

---

### Error Scenario 2: Redis Connection Failure

**Condition**: Redis server is down or network partition prevents connectivity.

**Response**:

- `checkCache()` catches RedisException
- Returns "error" for cache status
- Logs error with connection details
- Overall status becomes "degraded"
- HTTP 503 returned

**Recovery**:

- Application continues to function (cache is non-critical)
- Load balancer may keep instance in pool (depends on configuration)
- DevOps investigates Redis connectivity
- Once Redis recovers, health check automatically returns to "ok"

---

### Error Scenario 3: Slow Response Time

**Condition**: Health check takes longer than 200ms due to network latency or resource contention.

**Response**:

- Health check completes successfully
- Warning logged with elapsed time
- Response still returns 200 or 503 based on component status
- Monitoring system detects slow response

**Recovery**:

- Investigate database query performance
- Check Redis latency
- Review network connectivity
- Consider increasing timeout thresholds if persistent

---

### Error Scenario 4: Partial System Degradation

**Condition**: One component fails while others remain healthy.

**Response**:

- Failed component reports "error"
- Healthy components report "ok"
- Overall status is "degraded"
- HTTP 503 returned
- Detailed component status allows diagnosis

**Recovery**:

- DevOps identifies failed component from response
- Targeted investigation of failed component
- Other components continue operating normally
- System may remain partially functional

---

## Testing Strategy

### Unit Testing Approach

**HealthController Tests**:

- Test `check()` method with mocked database and cache services
- Verify correct HTTP status codes for all component state combinations
- Verify response JSON structure matches specification
- Test exception handling in component checkers

**Test Cases**:

```php
public function test_returns_200_when_all_healthy()
public function test_returns_503_when_database_fails()
public function test_returns_503_when_cache_fails()
public function test_returns_503_when_both_fail()
public function test_response_structure_is_correct()
public function test_logs_errors_without_exposing_details()
```

---

### Feature Testing Approach

**Integration Tests**:

- Test actual health check endpoint with real database and cache
- Verify response time is under 200ms
- Test with Docker containers running
- Test with containers stopped (failure scenarios)

**Test Cases**:

```php
public function test_health_endpoint_returns_ok_with_running_services()
public function test_health_endpoint_returns_503_when_mysql_stopped()
public function test_health_endpoint_returns_503_when_redis_stopped()
public function test_response_time_under_200ms()
public function test_endpoint_accessible_without_authentication()
```

---

### Property-Based Testing Approach

**Property Test Library**: Pest PHP with property testing plugin

**Properties to Test**:

1. **HTTP Status Consistency**: For any combination of component states, verify HTTP status code matches overall health
2. **Idempotency**: Multiple identical requests return identical responses
3. **Response Time**: All requests complete within 200ms threshold
4. **No Exception Leakage**: No 500 errors regardless of component failures

**Example Property Test**:

```php
test('health check always returns valid status values', function () {
    // Generate random component states
    $states = ['ok', 'error'];

    foreach ($states as $dbState) {
        foreach ($states as $cacheState) {
            // Mock component states
            $this->mockDatabase($dbState);
            $this->mockCache($cacheState);

            // Execute health check
            $response = $this->getJson('/api/v1/health');

            // Verify properties
            $response->assertJsonStructure(['status', 'db', 'cache']);

            $expectedStatus = ($dbState === 'ok' && $cacheState === 'ok') ? 'ok' : 'degraded';
            $expectedHttpCode = ($expectedStatus === 'ok') ? 200 : 503;

            $response->assertStatus($expectedHttpCode);
            $response->assertJson([
                'status' => $expectedStatus,
                'db' => $dbState,
                'cache' => $cacheState,
            ]);
        }
    }
});
```

---

## Performance Considerations

**Response Time Optimization**:

- Use `SELECT 1` instead of complex queries (minimal database overhead)
- Use Redis PING or simple write-read instead of complex operations
- Execute checks sequentially (parallel execution adds complexity without significant benefit for 2 checks)
- No external API calls or network requests beyond database and cache
- Minimal JSON serialization overhead

**Caching Strategy**:

- Health check results are NOT cached (must reflect real-time status)
- Each request performs fresh checks
- Acceptable overhead due to lightweight operations

**Load Impact**:

- Health check endpoint is lightweight (< 1ms CPU time)
- Can handle high frequency polling (every 5-10 seconds)
- No database writes (read-only for database check)
- Minimal Redis writes (5-second TTL test key)

**Scalability**:

- Stateless endpoint (no session or user context)
- Can be called from multiple load balancers simultaneously
- No locking or synchronization required
- Linear scaling with application instances

---

## Security Considerations

**Information Disclosure**:

- Response does not expose internal IP addresses, ports, or credentials
- Error messages are generic ("error" vs detailed exception messages)
- Detailed errors logged server-side only
- No stack traces in response

**Authentication**:

- Endpoint is intentionally unauthenticated (public access)
- Load balancers and monitoring tools need access without credentials
- No sensitive data exposed in response
- Rate limiting applied (60 req/min per IP) to prevent abuse

**Denial of Service**:

- Lightweight operations prevent resource exhaustion
- Timeouts prevent hanging connections
- Rate limiting prevents flood attacks
- No recursive or expensive operations

**Network Security**:

- Endpoint accessible only within private network (load balancer to app)
- Not exposed to public internet (Nginx configuration)
- HTTPS enforced in production (TLS termination at load balancer)

---

## Dependencies

**Laravel Framework**:

- Illuminate\Support\Facades\DB (database connectivity)
- Illuminate\Support\Facades\Cache (Redis connectivity)
- Illuminate\Http\JsonResponse (response formatting)
- Illuminate\Support\Facades\Log (error logging)

**PHP Extensions**:

- PDO (database connectivity)
- pdo_mysql (MySQL driver)
- redis (Redis connectivity)

**External Services**:

- MySQL 8.0 (database server)
- Redis 7.x (cache server)

**Infrastructure**:

- Docker containers (app, mysql, redis)
- Nginx (reverse proxy)
- Load balancer (production environment)

**Monitoring Tools** (optional):

- Prometheus (metrics collection)
- Grafana (visualization)
- Kubernetes (orchestration with liveness/readiness probes)
- AWS ELB/ALB (load balancer health checks)
