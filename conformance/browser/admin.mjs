export async function openAsAdmin(page, url) {
    await page.goto(url)
    await page.getByLabel('Email address').fill('admin@example.com')
    await page.getByLabel('Password', { exact: true }).fill('password')
    await page.getByRole('button', { name: 'Sign in' }).click()
    await page.waitForURL(url)
}
