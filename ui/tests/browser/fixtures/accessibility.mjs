import axe from 'axe-core'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'

export async function addTheme(page) {
    const require = createRequire(resolve('ui/package.json'))
    const { compile } = await import(require.resolve('@tailwindcss/node'))
    const compiler = await compile(readFileSync('ui/core/theme.css', 'utf8'), {
        base: resolve('ui/core'),
        onDependency() {},
        customCssResolver: async (id) =>
            id.startsWith('.') ? undefined : require.resolve(id),
    })
    await page.addStyleTag({ content: compiler.build([]) })
}

// Reduced motion doesn't shorten a transition already running, such as a popover
// fading in, and a scan during it measures the contrast of half-faded text.
export async function finishTransitions(page) {
    await page.evaluate(() =>
        Promise.all(
            document
                .getAnimations()
                .filter(
                    (animation) =>
                        animation.playState === 'running' &&
                        Number.isFinite(
                            animation.effect?.getComputedTiming().endTime,
                        ),
                )
                .map((animation) => animation.finished.catch(() => {})),
        ),
    )
}

export async function assertAccessible(page) {
    if (!(await page.evaluate(() => Boolean(window.axe)))) {
        await page.addScriptTag({ content: axe.source })
    }
    const failures = []
    for (const theme of ['light', 'dark']) {
        await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' })
        await finishTransitions(page)
        const violations = await page.evaluate(async (theme) => {
            document.documentElement.classList.toggle('dark', theme === 'dark')
            await new Promise(requestAnimationFrame)
            const results = await window.axe.run(document, {
                runOnly: {
                    type: 'tag',
                    values: [
                        'wcag2a',
                        'wcag2aa',
                        'wcag21a',
                        'wcag21aa',
                        'wcag22a',
                        'wcag22aa',
                    ],
                },
            })
            return results.violations.map(({ id, nodes }) => ({
                id,
                nodes: nodes.map(({ target, failureSummary }) => ({
                    target,
                    failureSummary,
                })),
            }))
        }, theme)
        if (violations.length) failures.push({ theme, violations })
    }
    await page.evaluate(() => document.documentElement.classList.remove('dark'))
    await page.emulateMedia({ colorScheme: null, reducedMotion: null })
    assert.deepEqual(failures, [])
}
