import { test, expect } from '@playwright/test';

test.use({ extraHTTPHeaders: { Accept: 'application/json' } });

test('register, login, and fetch the current user', async ({ request }) => {
  const stamp = Date.now();
  const email = `ci${stamp}@ypu.edu.sy`;
  const password = 'CiTestPass2026';

  const reg = await request.post('/api/register', {
    data: {
      full_name: 'CI User',
      email,
      student_id: String(stamp).slice(-10),
      password,
      password_confirmation: password,
    },
  });
  expect(reg.status()).toBe(201);

  const login = await request.post('/api/login', { data: { email, password } });
  expect(login.status()).toBe(200);
  const { token } = await login.json();
  expect(token).toBeTruthy();

  const me = await request.get('/api/user', {
    headers: { Authorization: `Bearer ${token}` },
  });
  expect(me.status()).toBe(200);
  expect((await me.json()).user.email).toBe(email);
});

test('login with wrong credentials returns 401', async ({ request }) => {
  const res = await request.post('/api/login', {
    data: { email: 'nobody@ypu.edu.sy', password: 'wrong-password' },
  });
  expect(res.status()).toBe(401);
});

test('register with a non-university email is rejected', async ({ request }) => {
  const res = await request.post('/api/register', {
    data: {
      name: 'Bad Domain',
      email: 'someone@gmail.com',
      student_id: '99999',
      password: 'CiTestPass2026',
      password_confirmation: 'CiTestPass2026',
    },
  });
  expect(res.status()).toBe(422);
});