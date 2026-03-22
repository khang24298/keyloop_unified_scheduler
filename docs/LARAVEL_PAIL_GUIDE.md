# Laravel Pail - Real-Time Log Viewer Guide

Laravel Pail is a real-time log viewer that lets you monitor your application logs directly from the command line with beautiful color-coded output.

## Quick Start

### Basic Usage

```bash
# Start Pail (tails all logs in real-time)
php artisan pail

# Or from Docker
make shell
php artisan pail
```

Once running, Pail will display all new log entries as they occur with color-coded severity levels.

## Filtering Logs

### Filter by Log Level

```bash
# Show only errors
php artisan pail --filter=error

# Show only warnings
php artisan pail --filter=warning

# Show info and above
php artisan pail --filter=info

# Show debug logs (most verbose)
php artisan pail --filter=debug
```

**Available log levels (from least to most severe):**

- `debug` - Detailed debug information
- `info` - Informational messages
- `notice` - Normal but significant events
- `warning` - Warning messages
- `error` - Error messages
- `critical` - Critical conditions
- `alert` - Action must be taken immediately
- `emergency` - System is unusable

### Filter by Message Content

```bash
# Show only logs containing "appointment"
php artisan pail --message=appointment

# Show only logs containing "cache"
php artisan pail --message=cache

# Show only logs containing "SQL" (database queries)
php artisan pail --message=SQL

# Combine with level filter
php artisan pail --filter=error --message=appointment
```

### Filter by User

```bash
# Show logs for a specific user ID
php artisan pail --user=42

# Show logs for authenticated users only
php artisan pail --user=*
```

## Advanced Usage

### Timeout Control

```bash
# Run indefinitely (default)
php artisan pail

# Run for 60 seconds then exit
php artisan pail --timeout=60

# No timeout (explicit)
php artisan pail --timeout=0
```

### Multiple Filters

```bash
# Errors containing "appointment" for user 42
php artisan pail --filter=error --message=appointment --user=42

# Warnings and errors only
php artisan pail --filter=warning
```

## Practical Examples

### 1. Monitor API Requests

```bash
# In one terminal, start Pail
php artisan pail --message=request

# In another terminal, make API calls
curl http://localhost:8000/api/v1/health
```

### 2. Debug Appointment Booking

```bash
# Watch appointment-related logs
php artisan pail --message=appointment

# Then test booking via API
curl -X POST http://localhost:8000/api/v1/appointments \
  -H "Authorization: Bearer {token}" \
  -H "Content-Type: application/json" \
  -d '{...}'
```

### 3. Monitor Database Queries

```bash
# Enable query logging in your code first
DB::enableQueryLog();

# Then watch for SQL queries
php artisan pail --message=SQL
```

### 4. Track Cache Operations

```bash
# Watch cache hits and misses
php artisan pail --message=cache
```

### 5. Monitor Errors Only

```bash
# Production-like monitoring
php artisan pail --filter=error
```

## Color Coding

Pail automatically color-codes log entries:

- 🔵 **Blue** - Debug
- 🟢 **Green** - Info
- 🟡 **Yellow** - Warning
- 🔴 **Red** - Error
- 🟣 **Purple** - Critical/Alert/Emergency

## Integration with Development Workflow

### Using with Docker

```bash
# Option 1: Run in Docker container
make shell
php artisan pail

# Option 2: Run from host (if you have PHP locally)
docker compose exec app php artisan pail
```

### Using with Composer Dev Script

The project includes a `composer dev` script that runs Pail automatically:

```bash
composer dev
```

This starts:

- PHP development server
- Queue worker
- **Laravel Pail** (log viewer)
- Vite dev server

All running concurrently with color-coded output!

## Tips & Tricks

### 1. Use Multiple Terminals

Run Pail in one terminal while testing in another:

```bash
# Terminal 1
php artisan pail --filter=error

# Terminal 2
php artisan test
```

### 2. Grep-like Filtering

```bash
# Find specific error messages
php artisan pail --message="SlotUnavailableException"

# Monitor specific service
php artisan pail --message="AppointmentService"
```

### 3. Debugging Cache Issues

```bash
# Watch cache operations
php artisan pail --message=cache

# Then test your cache logic
php artisan tinker
>>> Cache::put('test', 'value', 60);
>>> Cache::get('test');
```

### 4. Monitor Performance

```bash
# Watch for slow queries or operations
php artisan pail --message="duration_ms"
```

### 5. Exit Pail

Press `Ctrl+C` to stop Pail and return to the command line.

## Logging Best Practices for Pail

To get the most out of Pail, structure your logs properly:

### Good Logging Examples

```php
// Structured logging with context
Log::info('Appointment created', [
    'appointment_uuid' => $appointment->uuid,
    'customer_uuid' => $customer->uuid,
    'dealership_uuid' => $dealership->uuid,
    'duration_ms' => $duration,
]);

// Error logging with context
Log::error('Slot unavailable', [
    'reason' => 'service_bay_occupied',
    'bay_uuid' => $bay->uuid,
    'requested_start' => $start,
    'requested_end' => $end,
]);

// Cache operations
Log::debug('Cache hit', [
    'key' => $cacheKey,
    'ttl_remaining' => $ttl,
]);
```

### Searchable Keywords

Use consistent keywords in your logs:

- `appointment.created`
- `appointment.cancelled`
- `cache.hit`
- `cache.miss`
- `query.slow`
- `auth.failed`

Then filter with:

```bash
php artisan pail --message="appointment.created"
```

## Troubleshooting

### Pail Not Showing Logs

**Problem:** Pail starts but shows no output

**Solutions:**

1. Check log file exists:

```bash
ls -la storage/logs/laravel.log
```

2. Check log permissions:

```bash
chmod -R 775 storage/logs
```

3. Verify logging is enabled in `.env`:

```bash
LOG_CHANNEL=stack
LOG_LEVEL=debug
```

4. Generate some logs:

```bash
php artisan tinker
>>> Log::info('Test log from Tinker');
```

### Pail Shows "No logs found"

**Problem:** Old logs but no new ones

**Solution:** Pail only shows NEW logs after it starts. To see existing logs:

```bash
# View existing logs
tail -f storage/logs/laravel.log

# Or clear old logs and start fresh
> storage/logs/laravel.log
php artisan pail
```

### Pail Exits Immediately

**Problem:** Pail starts and exits right away

**Solution:** This is normal if there's no activity. It will show logs as they occur. Keep it running and trigger some activity:

```bash
# Terminal 1
php artisan pail

# Terminal 2
curl http://localhost:8000/api/v1/health
```

## Comparison with Other Tools

| Feature          | Pail | tail -f        | Telescope             |
| ---------------- | ---- | -------------- | --------------------- |
| Real-time        | ✅   | ✅             | ✅                    |
| Color-coded      | ✅   | ❌             | ✅                    |
| Filtering        | ✅   | ❌ (need grep) | ✅                    |
| Lightweight      | ✅   | ✅             | ❌                    |
| No setup         | ✅   | ✅             | ❌ (requires install) |
| Web UI           | ❌   | ❌             | ✅                    |
| Query inspection | ❌   | ❌             | ✅                    |
| Request details  | ❌   | ❌             | ✅                    |

**When to use Pail:**

- Quick debugging during development
- Monitoring logs in real-time
- Lightweight alternative to Telescope
- CI/CD environments

**When to use Telescope:**

- Need web UI for log browsing
- Want to inspect database queries
- Need request/response details
- Debugging complex issues

## Additional Resources

- [Laravel Pail Documentation](https://laravel.com/docs/11.x/pail)
- [Laravel Logging Documentation](https://laravel.com/docs/11.x/logging)
- Project logging configuration: `config/logging.php`

## Quick Reference

```bash
# Basic commands
php artisan pail                              # Start Pail
php artisan pail --filter=error               # Errors only
php artisan pail --message=appointment        # Filter by keyword
php artisan pail --user=42                    # Filter by user
php artisan pail --timeout=60                 # Run for 60 seconds

# Combined filters
php artisan pail --filter=error --message=appointment
php artisan pail --filter=warning --user=*

# Exit
Ctrl+C
```

---

**Pro Tip:** Keep Pail running in a dedicated terminal during development. It's like having a live dashboard of your application's activity!
