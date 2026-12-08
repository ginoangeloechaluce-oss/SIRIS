import http from 'k6/http';
import { check } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://localhost:8080';
const EMAIL = __ENV.SIRIS_EMAIL;
const PASSWORD = __ENV.SIRIS_PASSWORD;
const VUS = Number(__ENV.VUS || 1);

export const options = {
  scenarios: {
    request_submission: {
      executor: 'per-vu-iterations',
      vus: VUS,
      iterations: 1,
      maxDuration: '2m',
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
  },
};

export function setup() {
  if (!EMAIL || !PASSWORD) {
    throw new Error(
      'Set SIRIS_EMAIL and SIRIS_PASSWORD before running the test.'
    );
  }

  const jar = http.cookieJar();

  const csrfResponse = http.get(`${BASE_URL}/sanctum/csrf-cookie`);

  if (csrfResponse.status < 200 || csrfResponse.status >= 300) {
    throw new Error(`CSRF request failed: HTTP ${csrfResponse.status}`);
  }

  const xsrfCookie = jar.cookiesForURL(BASE_URL)['XSRF-TOKEN']?.[0];

  if (!xsrfCookie) {
    throw new Error('CSRF cookie was not received.');
  }

  const loginResponse = http.post(
    `${BASE_URL}/login`,
    JSON.stringify({
      email: EMAIL,
      password: PASSWORD,
    }),
    {
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie),
      },
      redirects: 0,
    }
  );

  if (loginResponse.status !== 200) {
    throw new Error(`Login failed: HTTP ${loginResponse.status}`);
  }

  const cookies = jar.cookiesForURL(BASE_URL);
  console.log(
    `Cookies after login: ${Object.keys(cookies).join(', ') || '(none)'}`
  );
  console.log(
    `Session cookie present: ${Boolean(cookies['siris-session']?.[0])}; ` +
    `XSRF cookie present: ${Boolean(cookies['XSRF-TOKEN']?.[0])}`
  );
  const sessionCookie = cookies['siris-session']?.[0];
  const authenticatedXsrfCookie = cookies['XSRF-TOKEN']?.[0];

  if (!sessionCookie) {
    throw new Error('Authenticated session cookie was not received.');
  }

  if (!authenticatedXsrfCookie) {
    throw new Error('Authenticated XSRF cookie was not received.');
  }

  return {
    sessionCookie,
    xsrfCookie: authenticatedXsrfCookie,
    runId: Date.now(),
  };
}

export default function (data) {
  const jar = http.cookieJar();

  jar.set(BASE_URL, 'siris-session', data.sessionCookie);
  jar.set(BASE_URL, 'XSRF-TOKEN', data.xsrfCookie);

  const purpose =
    `SIRIS synthetic performance test ${data.runId} VU-${__VU}`;

  const payload = {
    purpose,
    items: [
      {
        inventory_item_id: 11,
        quantity_requested: 1,
        remarks: 'Synthetic performance test; no physical issuance.',
      },
    ],
  };

  const response = http.post(
    `${BASE_URL}/api/requests`,
    JSON.stringify(payload),
    {
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        Origin: BASE_URL,
        'X-XSRF-TOKEN': decodeURIComponent(data.xsrfCookie),
        Referer: `${BASE_URL}/`,
      },
      tags: {
        transaction: 'supply_request_write',
      },
    }
  );

  const statusOK = check(response, {
    'request submission returns HTTP 201': (r) => r.status === 201,
  });

  let body = null;

  try {
    body = response.json();
  } catch (_) {
    // The status check will report a failed response if JSON is absent.
  }

  const responseOK = check(body, {
    'response confirms pending status': (b) =>
      b !== null &&
      b.data !== undefined &&
      b.data.status === 'pending',
    'response contains request ID': (b) =>
      b !== null &&
      b.data !== undefined &&
      Number.isInteger(Number(b.data.id)),
  });

  if (!statusOK || !responseOK) {
    console.error(
      `VU ${__VU}: HTTP ${response.status}; ` +
      `response=${String(response.body || '').slice(0, 500)}`
    );
  } else {
    console.log(
      `VU ${__VU}: created synthetic request ID ${body.data.id}`
    );
  }
}
