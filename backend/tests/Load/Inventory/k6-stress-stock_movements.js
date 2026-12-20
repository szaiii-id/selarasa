import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { SharedArray } from 'k6/data';
import { Rate, Trend, Counter } from 'k6/metrics';

// =========================================================================
// CUSTOM METRICS
// =========================================================================
const csrfSuccessRate = new Rate('csrf_success_rate');
const loginSuccessRate = new Rate('login_success_rate');
const stockInSuccessRate = new Rate('stock_in_success');
const stockOutSuccessRate = new Rate('stock_out_success');
const adjustmentSuccessRate = new Rate('adjustment_success');
const getMovementsSuccessRate = new Rate('get_movements_success');

const stockInDuration = new Trend('stock_in_duration', true);
const stockOutDuration = new Trend('stock_out_duration', true);
const adjustmentDuration = new Trend('adjustment_duration', true);
const getMovementsDuration = new Trend('get_movements_duration', true);

const totalStockIn = new Counter('total_stock_in');
const totalStockOut = new Counter('total_stock_out');
const totalAdjustments = new Counter('total_adjustments');
const insufficientStockErrors = new Counter('insufficient_stock_errors');
const serverErrors = new Counter('server_errors');

// =========================================================================
// CONFIGURATION - STRESS TEST
// =========================================================================
// Skenario: Naikkan VUs bertahap sampai sistem mencapai breaking point.
// Threshold longgar karena tujuannya mencari batas sistem.
export const options = {
    scenarios: {
        stress_stock_movements: {
            executor: 'ramping-vus',
            startVUs: 0,
            stages: [
                { duration: '30s', target: 50 },    // Warm-up
                { duration: '1m',  target: 100 },   // Baseline load
                { duration: '1m',  target: 200 },   // Stress 1
                { duration: '1m',  target: 400 },   // Stress 2
                { duration: '1m',  target: 800 },   // Stress 3 — break point area
                { duration: '1m',  target: 800 },   // Hold at break point
                { duration: '30s', target: 0 },     // Cool down
            ],
            gracefulRampDown: '30s',
        },
    },
    thresholds: {
        // Threshold longgar karena stress test mencari batas sistem
        'csrf_success_rate': ['rate>0.90'],
        'login_success_rate': ['rate>0.85'],

        'http_req_duration{type:stock_in}': ['p(95)<3000'],
        'stock_in_success': ['rate>0.80'],

        'http_req_duration{type:stock_out}': ['p(95)<3000'],
        'stock_out_success': ['rate>0.75'],

        'http_req_duration{type:get_movements}': ['p(95)<2000'],
        'get_movements_success': ['rate>0.80'],

        // Toleransi lebih besar karena stress test
        'http_req_failed': ['rate<0.30'],
    },
};

// =========================================================================
// ENVIRONMENT & TEST DATA
// =========================================================================
const BASE_URL = __ENV.BASE_URL || 'http://localhost:8001';
const FRONTEND_URL = __ENV.FRONTEND_URL || 'http://localhost:5174';
const PASSWORD = __ENV.TEST_PASSWORD || 'password_testing_123';
const MATERIAL_ID = parseInt(__ENV.MATERIAL_ID) || 1;

const managers = new SharedArray('managers', function () {
    const count = parseInt(__ENV.USER_COUNT) || 20;
    const password = __ENV.TEST_PASSWORD || 'password_testing_123';
    return Array.from({ length: count }, (_, i) => ({
        username: `manager_test_${i + 1}`,
        password: password,
    }));
});

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================
function getXsrfToken(cookies) {
    if (!cookies || !cookies['XSRF-TOKEN']) return '';
    try {
        const c = cookies['XSRF-TOKEN'];
        if (Array.isArray(c) && c.length > 0) return decodeURIComponent(c[0].value);
        if (typeof c === 'string') return decodeURIComponent(c);
    } catch (e) {}
    return '';
}

// POST /movements requires an Idempotency-Key. Each request needs its own,
// otherwise concurrent requests would replay instead of writing.
function movementHeaders(baseHeaders) {
    return {
        ...baseHeaders,
        'Idempotency-Key': `k6-${__VU}-${__ITER}-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    };
}
function getBaseHeaders() {
    return {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'Referer': FRONTEND_URL,
        'Origin': FRONTEND_URL,
        'User-Agent': 'k6-stress-test',
    };
}

function logError(phase, response, user) {
    let errorMsg = 'Unknown error';
    let status = 'N/A';
    if (response) {
        status = response.status;
        if (response.body) {
            errorMsg = response.body.substring(0, 200);
            try {
                const j = JSON.parse(response.body);
                if (j && j.message) errorMsg = `Message: ${j.message}`;
            } catch (e) {}
        }
    }
    console.error(`[VU ${__VU}] ${phase} FAILED | User: ${user.username} | Status: ${status} | Error: ${errorMsg}`);
}

function performCsrfHandshake(jar) {
    let res;
    try {
        res = http.get(`${BASE_URL}/sanctum/csrf-cookie`, {
            headers: getBaseHeaders(),
            jar: jar,
            tags: { type: 'csrf_handshake' },
        });
    } catch (e) {
        return { token: '', success: false };
    }
    const token = getXsrfToken(res.cookies);
    const success = (res.status === 200 || res.status === 204) && token.length > 0;
    csrfSuccessRate.add(success);
    return { token, success };
}

function performLogin(jar, csrfToken, user) {
    const payload = JSON.stringify({ username: user.username, password: user.password });
    let res;
    try {
        res = http.post(`${BASE_URL}/api-test/v1/backoffice/auth/login`, payload, {
            headers: {
                ...getBaseHeaders(),
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfToken,
            },
            jar: jar,
            tags: { type: 'backoffice_login' },
        });
    } catch (e) {
        return { success: false };
    }
    const success = res.status === 200;
    loginSuccessRate.add(success);
    return { success };
}

// =========================================================================
// MAIN TEST SCENARIO - STRESS
// =========================================================================
export default function () {
    const user = managers[(__VU - 1) % managers.length];
    const jar = http.cookieJar();

    const csrf = performCsrfHandshake(jar);
    if (!csrf.success) return;

    const login = performLogin(jar, csrf.token, user);
    if (!login.success) return;

    const refresh = performCsrfHandshake(jar);
    if (!refresh.success) return;

    const authHeaders = {
        ...getBaseHeaders(),
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': refresh.token,
    };

    const getHeaders = {
        ...getBaseHeaders(),
        'X-XSRF-TOKEN': refresh.token,
    };

    // STRESS: Full cycle IN → OUT → GET → ADJUSTMENT
    // Setiap iterasi melakukan 4 operasi untuk memperbesar beban

    // 1. STOCK IN
    group('Stress: Stock IN', function () {
        const uniqueRef = `STRESS-IN-${__VU}-${__ITER}-${Date.now()}`;
        const payload = JSON.stringify({
            raw_material_id: MATERIAL_ID,
            movement_type: 'IN',
            quantity: 2,
            reason: 'K6 stress IN',
            reference_id: uniqueRef,
        });

        const start = Date.now();
        const res = http.post(`${BASE_URL}/api-test/v1/backoffice/inventory/movements`, payload, {
            headers: movementHeaders(authHeaders), jar: jar, tags: { type: 'stock_in' },
        });
        stockInDuration.add(Date.now() - start);

        const success = res.status === 201;
        stockInSuccessRate.add(success);

        if (success) {
            totalStockIn.add(1);
        } else if (res.status >= 500) {
            serverErrors.add(1);
        } else {
            logError('STRESS_IN', res, user);
        }
    });

    // 2. STOCK OUT
    group('Stress: Stock OUT', function () {
        const uniqueRef = `STRESS-OUT-${__VU}-${__ITER}-${Date.now()}`;
        const payload = JSON.stringify({
            raw_material_id: MATERIAL_ID,
            movement_type: 'OUT',
            quantity: 1,
            reason: 'K6 stress OUT',
            reference_id: uniqueRef,
        });

        const start = Date.now();
        const res = http.post(`${BASE_URL}/api-test/v1/backoffice/inventory/movements`, payload, {
            headers: movementHeaders(authHeaders), jar: jar, tags: { type: 'stock_out' },
        });
        stockOutDuration.add(Date.now() - start);

        const success = res.status === 201;
        stockOutSuccessRate.add(success);

        if (success) {
            totalStockOut.add(1);
        } else if (res.status === 422) {
            insufficientStockErrors.add(1);
        } else if (res.status >= 500) {
            serverErrors.add(1);
        }
    });

    // 3. ADJUSTMENT
    group('Stress: Adjustment', function () {
        const uniqueRef = `STRESS-ADJ-${__VU}-${__ITER}-${Date.now()}`;
        const payload = JSON.stringify({
            raw_material_id: MATERIAL_ID,
            movement_type: 'ADJUSTMENT',
            quantity: 1,
            reason: 'K6 stress adjustment',
            reference_id: uniqueRef,
        });

        const start = Date.now();
        const res = http.post(`${BASE_URL}/api-test/v1/backoffice/inventory/movements`, payload, {
            headers: movementHeaders(authHeaders), jar: jar, tags: { type: 'adjustment' },
        });
        adjustmentDuration.add(Date.now() - start);

        const success = res.status === 201;
        adjustmentSuccessRate.add(success);

        if (success) {
            totalAdjustments.add(1);
        } else if (res.status >= 500) {
            serverErrors.add(1);
        }
    });

    // 4. GET MOVEMENTS
    group('Stress: Get Movements', function () {
        const start = Date.now();
        const res = http.get(
            `${BASE_URL}/api-test/v1/backoffice/inventory/movements?raw_material_id=${MATERIAL_ID}&per_page=20`,
            { headers: getHeaders, jar: jar, tags: { type: 'get_movements' } }
        );
        getMovementsDuration.add(Date.now() - start);

        const success = res.status === 200;
        getMovementsSuccessRate.add(success);

        if (!success && res.status >= 500) {
            serverErrors.add(1);
        }

        check(res, {
            'Get movements status is 200': (r) => r.status === 200,
        });
    });

    // Minimal think time
    sleep(Math.random() * 0.5);
}

export function setup() {
    console.log('=== STRESS Test: Stock Movements ===');
    console.log(`Base URL: ${BASE_URL}`);
    console.log(`Target Material ID: ${MATERIAL_ID}`);
    console.log('Scenario: 0 → 50 → 100 → 200 → 400 → 800 VUs');
    console.log('Finding breaking point of the system...');
    console.log('===================================');

    try {
        const health = http.get(`${BASE_URL}/sanctum/csrf-cookie`, { headers: getBaseHeaders() });
        console.log(`Initial CSRF check: ${health.status}`);
    } catch (e) {
        console.error(`Cannot connect: ${e.message}`);
    }

    return { startTime: new Date().toISOString() };
}

export function teardown(data) {
    console.log('\n=== Stress Test Summary ===');
    console.log(`Total Stock IN: ${totalStockIn.count}`);
    console.log(`Total Stock OUT: ${totalStockOut.count}`);
    console.log(`Total Adjustments: ${totalAdjustments.count}`);
    console.log(`Insufficient Stock Errors: ${insufficientStockErrors.count}`);
    console.log(`Server Errors (5xx): ${serverErrors.count}`);
    console.log(`End Time: ${new Date().toISOString()}`);
    console.log('==========================');
}