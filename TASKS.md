# WarriorPlus for WC - Implementation Task List

## Phase 1: CRITICAL SECURITY FIXES (Week 1-2)
**Status: BLOCKING - Must complete before production**

- [ ] **Task 1.1: Add IPN Signature Verification**
  - Add HMAC signature validation to verify IPN requests from WarriorPlus
  - File: `class-warriorplus-for-wc-ipn.php:78`
  - Estimated: 4 hours

- [ ] **Task 1.2: Implement IP Whitelist**
  - Add WarriorPlus server IP validation to IPN endpoint
  - Create settings field for allowed IPs
  - Files: `class-warriorplus-for-wc-ipn.php`, `class-warriorplus-for-wc-settings.php`
  - Estimated: 3 hours

- [ ] **Task 1.3: Add Rate Limiting to IPN Endpoint**
  - Implement rate limiting (10 requests/minute per IP)
  - Use WordPress transients for tracking
  - File: `class-warriorplus-for-wc-ipn.php:65`
  - Estimated: 3 hours

- [ ] **Task 1.4: Add IPN Request Logging**
  - Log all IPN attempts (success and failure) for audit trail
  - Create admin page to view IPN logs
  - Create custom database table for logs
  - Estimated: 6 hours

- [ ] **Task 1.5: Validate Product/Variation IDs**
  - Add input validation: cast to `absint()` before use
  - Files: `class-warriorplus-for-wc-core.php:166`, `class-warriorplus-for-wc-ipn.php:86`
  - Estimated: 1 hour

**Phase 1 Total: ~17 hours (2-3 days)**

---

## Phase 2: CRITICAL PERFORMANCE FIXES (Week 3-4)
**Status: BLOCKING - Required for basic scalability**

- [ ] **Task 2.1: Remove flush_rewrite_rules() from init Hook**
  - Move to activation/deactivation hooks only
  - File: `class-warriorplus-for-wc-core.php:143`
  - Estimated: 1 hour
  - **Impact: 500ms+ savings per page load**

- [ ] **Task 2.2: Create Custom Lookup Table**
  - Create `wp_warriorplus_product_mapping` table
  - Columns: `id`, `warriorplus_product_id`, `wc_product_id`, `wc_variation_id`
  - Add database indexes on `warriorplus_product_id`
  - Migrate existing meta data to table
  - Estimated: 8 hours
  - **Impact: 100x faster queries**

- [ ] **Task 2.3: Replace Meta Queries with Table Lookups**
  - Update product lookup to use custom table
  - Update refund lookup to use custom table
  - Files: `class-warriorplus-for-wc-core.php:186`, `class-warriorplus-for-wc-order.php:225`
  - Estimated: 4 hours

- [ ] **Task 2.4: Implement Object Caching**
  - Add `wp_cache_get/set` for product lookups
  - Cache for 1 hour (3600 seconds)
  - Files: All lookup methods
  - Estimated: 3 hours
  - **Impact: 90% reduction in database queries**

- [ ] **Task 2.5: Cache Dashboard Widget Queries**
  - Add transient caching (15 minutes) for dashboard widget
  - File: `class-warriorplus-for-wc-admin.php:306`
  - Estimated: 2 hours

**Phase 2 Total: ~18 hours (2-3 days)**

---

## Phase 3: SCALABILITY INFRASTRUCTURE (Week 5-6)
**Status: HIGH PRIORITY - Required for >100 orders/hour**

- [ ] **Task 3.1: Integrate WooCommerce Action Scheduler**
  - Add dependency check for Action Scheduler
  - Create background job handler class
  - Estimated: 4 hours

- [ ] **Task 3.2: Make IPN Processing Asynchronous**
  - IPN endpoint queues job and returns 200 immediately
  - Process order creation in background
  - File: `class-warriorplus-for-wc-ipn.php:65`
  - Estimated: 6 hours
  - **Impact: IPN response time <100ms**

- [ ] **Task 3.3: Add Idempotency for Duplicate IPNs**
  - Check if transaction ID already processed before creating order
  - Store processed transaction IDs in transients (24 hours)
  - Prevent duplicate orders from WarriorPlus retries
  - File: `class-warriorplus-for-wc-order.php:49`
  - Estimated: 4 hours

- [ ] **Task 3.4: Create Dead Letter Queue**
  - Store failed IPN processing attempts
  - Add admin page to view and retry failed IPNs
  - Create custom table: `wp_warriorplus_failed_ipns`
  - Estimated: 6 hours

- [ ] **Task 3.5: Add Redis/Memcached Support**
  - Add detection for Redis/Memcached
  - Use for object caching if available
  - Fallback to WordPress transients
  - Estimated: 4 hours

**Phase 3 Total: ~24 hours (3-4 days)**

---

## Phase 4: TESTING & QUALITY (Week 7-8)
**Status: MEDIUM PRIORITY - Quality assurance**

- [ ] **Task 4.1: Set Up PHPUnit**
  - Add `composer.json` with PHPUnit dependency
  - Create `tests/` directory structure
  - Add `phpunit.xml` configuration
  - Estimated: 2 hours

- [ ] **Task 4.2: Write Unit Tests**
  - Test IPN class (all transaction types)
  - Test Order class (sale, refund, subscriptions)
  - Test User class (creation logic)
  - Test Core class (product lookup)
  - Target: 80%+ code coverage
  - Estimated: 16 hours

- [ ] **Task 4.3: Write Integration Tests**
  - Test full IPN flow (end-to-end)
  - Test async processing with Action Scheduler
  - Test rate limiting
  - Test idempotency
  - Estimated: 8 hours

- [ ] **Task 4.4: Set Up GitHub Actions CI/CD**
  - Create `.github/workflows/tests.yml`
  - Run PHPUnit on every push
  - Run PHP CodeSniffer for standards
  - Estimated: 3 hours

- [ ] **Task 4.5: Load Testing**
  - Use Apache Bench or k6 to simulate 100+ concurrent IPNs
  - Test database under load
  - Identify bottlenecks
  - Document performance benchmarks
  - Estimated: 4 hours

**Phase 4 Total: ~33 hours (4-5 days)**

---

## Phase 5: DOCUMENTATION & POLISH (Week 9)
**Status: LOW PRIORITY - Nice to have**

- [ ] **Task 5.1: Create README.md**
  - Installation instructions
  - Configuration guide
  - WarriorPlus setup steps
  - Troubleshooting section
  - Estimated: 3 hours

- [ ] **Task 5.2: Create CHANGELOG.md**
  - Document all changes from v1.2.0
  - Follow Keep a Changelog format
  - Estimated: 1 hour

- [ ] **Task 5.3: Create API Documentation**
  - Document all 60+ action/filter hooks
  - Add usage examples for each hook
  - Create developer guide
  - Estimated: 6 hours

- [ ] **Task 5.4: Add Type Hints (PHP 7.4+)**
  - Add scalar type hints to all methods
  - Add return type declarations
  - Add strict_types declaration
  - Estimated: 4 hours

- [ ] **Task 5.5: Improve Error Handling**
  - Replace `error_log()` with WooCommerce Logger
  - Add structured logging with context
  - Add admin notices for common errors
  - Estimated: 4 hours

**Phase 5 Total: ~18 hours (2-3 days)**

---

## QUICK REFERENCE

### Must Do (Blocking Production)
1. Fix IPN signature verification (Task 1.1-1.5)
2. Fix rewrite rules flush (Task 2.1)
3. Add rate limiting (Task 1.3)

### Should Do (For Scale >100 orders/hour)
4. Custom lookup table (Task 2.2-2.3)
5. Async processing (Task 3.2)
6. Idempotency (Task 3.3)
7. Object caching (Task 2.4)

### Nice to Have
8. Tests (Task 4.1-4.3)
9. Documentation (Task 5.1-5.3)
10. Type hints (Task 5.4)

---

## ESTIMATED TIMELINE

| Phase | Duration | Hours | Priority |
|-------|----------|-------|----------|
| Phase 1: Security | 2-3 days | 17h | CRITICAL |
| Phase 2: Performance | 2-3 days | 18h | CRITICAL |
| Phase 3: Scalability | 3-4 days | 24h | HIGH |
| Phase 4: Testing | 4-5 days | 33h | MEDIUM |
| Phase 5: Documentation | 2-3 days | 18h | LOW |
| **TOTAL** | **6-8 weeks** | **110h** | |

---

## QUICK START (Minimum Viable Fix)

If you only have **1 week**, do these tasks in order:

1. ✅ Task 1.1: IPN Signature Verification (4h)
2. ✅ Task 1.3: Rate Limiting (3h)
3. ✅ Task 2.1: Remove flush_rewrite_rules (1h)
4. ✅ Task 2.2: Custom Lookup Table (8h)
5. ✅ Task 2.3: Replace Meta Queries (4h)
6. ✅ Task 3.3: Add Idempotency (4h)

**Total: ~24 hours (3-4 days)**

This will make the plugin **production-safe** and handle **moderate traffic** (up to 500 orders/day).
