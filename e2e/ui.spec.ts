import { test, expect } from '@playwright/test';

test('admin login page renders its form', async ({ page }) => {
  await page.goto('/admin/login');
  await expect(page.locator('input[type="email"]')).toBeVisible();
  await expect(page.locator('input[type="password"]')).toBeVisible();
});

test('wrong credentials show an error message', async ({ page }) => {
  await page.goto('/admin/login');
  await page.locator('input[type="email"]').fill('it.head@smart-services.local');
  await page.locator('input[type="password"]').fill('wrong-password');
  await page.locator('button[type="submit"]').click();
  await expect(page.getByText(/credentials|الاعتماد/).first()).toBeVisible();
});

test('seeded department head can sign in', async ({ page }) => {
  await page.goto('/admin/login');
  await page.locator('input[type="email"]').fill('it.head@smart-services.local');
  await page.locator('input[type="password"]').fill(
    process.env.DEPARTMENT_HEAD_PASSWORD ?? 'CiOnlyPass2026',
  );
  await page.locator('button[type="submit"]').click();
  await expect(page).not.toHaveURL(/\/admin\/login/);
});