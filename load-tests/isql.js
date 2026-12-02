// Kịch bản đo tải iSQL. Cách chạy: xem load-tests/README.md.
import http from 'k6/http';
import { sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Counter, Trend } from 'k6/metrics';
import exec from 'k6/execution';

const BASE = __ENV.BASE || 'http://nginx';
const SCENARIO = __ENV.SCENARIO || 'single';
const VUS = Number(__ENV.VUS || 5);
const RATE = Number(__ENV.RATE || 10);
const DURATION = __ENV.DURATION || '45s';
const OFFSET = Number(__ENV.OFFSET || 0);

const data = new SharedArray('data', () => [JSON.parse(open(__ENV.DATA || '/data.json'))]);
const { activityId, problemId, users } = data[0];

const NAMES = ['status', 'attempt', 'notifications', 'permissions', 'run_sql', 'save', 'start', 'submit'];
const trends = Object.fromEntries(NAMES.map((n) => [n, new Trend(`t_${n}`, true)]));
const failures = new Counter('failures');
const answered = new Counter('sql_answers_accepted');
const rejected = new Counter('sql_answers_not_accepted');

function call(name, userIndex, method, path, body, timeout = '90s') {
  const user = users[userIndex % users.length];
  const response = http.request(method, `${BASE}${path}`, body ? JSON.stringify(body) : null, {
    headers: { Authorization: `Bearer ${user.token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
    timeout,
    tags: { name },
  });
  trends[name].add(response.timings.duration);
  if (response.status < 200 || response.status >= 300) {
    failures.add(1, { name, status: String(response.status) });
    if (__ITER < 2) console.warn(`${name} -> ${response.status} ${String(response.body).slice(0, 200)}`);
  }
  return response;
}

const attempts = `/api/student/activity-attempts/${activityId}`;
const calls = {
  status: (i) => call('status', i, 'GET', '/api/exam-auth/status'),
  attempt: (i) => call('attempt', i, 'GET', `${attempts}?source=Assignments`),
  notifications: (i) => call('notifications', i, 'GET', '/api/notifications'),
  permissions: (i) => call('permissions', i, 'GET', '/api/auth/permissions'),
  start: (i) => call('start', i, 'POST', `${attempts}/start`, { source: 'Assignments' }),
  save: (i) => call('save', i, 'POST', `${attempts}/save`, {
    source: 'Assignments',
    drafts: { [problemId]: { questions: users[i % users.length].answers } },
  }),
  run_sql: (i, turn) => {
    const queries = Object.entries(users[i % users.length].answers.SQL);
    const [questionId, query] = queries[turn % queries.length];
    const response = call('run_sql', i, 'POST', `/api/problems/${problemId}/workspace/run`,
      { part: 'SQL', solutionId: questionId, query, source: 'Assignments', context: activityId });
    if (response.status === 200) {
      const status = String(response.json('status'));
      // "Chạy" trả Success khi script chạy được; không so với đáp án.
      if (status === 'Success' || status === 'Accepted') answered.add(1);
      else {
        rejected.add(1);
        if (__ITER < 1) console.warn(`run_sql status=${status} ${String(response.json('message')).slice(0, 200)}`);
      }
    }
    return response;
  },
  // Nộp cả bài: chấm mọi câu ngay trong request.
  submit: (i) => call('submit', i, 'POST', `${attempts}/submit`, {
    source: 'Assignments',
    drafts: { [problemId]: { questions: users[i % users.length].answers } },
  }, '600s'),
};

// Tần suất một sinh viên đang thi: trạng thái mỗi 2,5 giây, lượt làm mỗi 5 giây, thông báo mỗi 30 giây.
function pollOnce() {
  const i = exec.scenario.iterationInTest;
  const pick = (i * 0.6180339887) % 1;
  const name = pick < 0.63 ? 'status' : pick < 0.95 ? 'attempt' : 'notifications';
  calls[name](Math.floor(i / 3));
}

const arrival = (rate, fn) => ({
  executor: 'constant-arrival-rate', exec: fn, rate: Math.max(1, Math.round(rate * 10)), timeUnit: '10s',
  duration: DURATION, preAllocatedVUs: 40, maxVUs: 60, gracefulStop: '60s',
});

const scenarios = {
  single: { single: { executor: 'shared-iterations', exec: 'single', vus: 1, iterations: 6, maxDuration: '5m' } },
  poll: { poll: arrival(RATE, 'poll') },
  run: { run: { executor: 'constant-vus', exec: 'run', vus: VUS, duration: DURATION, gracefulStop: '90s' } },
  // VUS sinh viên cùng làm bài: hỏi định kỳ, lưu nháp mỗi 10 giây, chạy một câu khoảng mỗi 30 giây.
  exam: {
    poll: arrival(VUS * 0.63, 'poll'),
    students: { executor: 'constant-vus', exec: 'student', vus: VUS, duration: DURATION, gracefulStop: '90s' },
  },
  // VUS sinh viên nộp bài cùng một lúc.
  submit: { submit: { executor: 'per-vu-iterations', exec: 'submit', vus: VUS, iterations: 1, maxDuration: '15m' } },
};

export const options = {
  scenarios: scenarios[SCENARIO],
  setupTimeout: '5m',
  summaryTrendStats: ['count', 'avg', 'med', 'p(95)', 'max'],
  // Dừng sớm nếu hơn nửa số request lỗi, để không dồn tải lên máy đã nghẽn.
  thresholds: SCENARIO === 'submit' ? {} : {
    http_req_failed: [{ threshold: 'rate<0.5', abortOnFail: true, delayAbortEval: '20s' }],
  },
};

export function setup() {
  const needed = SCENARIO === 'submit' || SCENARIO === 'exam' ? VUS : users.length;
  for (let i = 0; i < needed; i++) calls.start(i + OFFSET);
}

export function single() {
  const i = __ITER;
  calls.status(i);
  calls.attempt(i);
  calls.notifications(i);
  calls.permissions(i);
  calls.save(i);
  calls.run_sql(i, i);
}

export function poll() {
  pollOnce();
}

export function run() {
  calls.run_sql(__VU - 1 + OFFSET, __ITER);
  sleep(0.5);
}

export function student() {
  const i = exec.scenario.iterationInInstance === undefined ? __VU - 1 : (__VU - 1) % VUS;
  sleep(Math.random() * 5);
  calls.save(i);
  sleep(10);
  calls.save(i);
  sleep(5 + Math.random() * 10);
  calls.run_sql(i, __ITER);
}

export function submit() {
  calls.submit(__VU - 1 + OFFSET);
}
