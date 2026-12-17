import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { Agent, request } from 'node:http'
import { execFileSync } from 'node:child_process'

const [port, ...processIds] = process.argv.slice(2)
assert.ok(port && processIds.length, 'Pass the HTTP port and all server PIDs')
const clients = Number(process.env.CLIENTS ?? 4)
const requests = Number(process.env.REQUESTS ?? 250)
const ticks = Number(execFileSync('getconf', ['CLK_TCK']))
const pages = [
    'dashboard',
    'sections',
    'contact',
    'publishing',
    'teams',
    'projects',
    'file-uploads',
    'site',
    'billing',
    'settings',
]

function resources() {
    let cpu = 0
    let memory = 0
    for (const id of processIds) {
        const stat = readFileSync(`/proc/${id}/stat`, 'utf8')
            .split(') ')[1]
            .split(' ')
        cpu += (Number(stat[11]) + Number(stat[12])) / ticks
        memory +=
            Number(
                readFileSync(`/proc/${id}/smaps_rollup`, 'utf8').match(
                    /^Pss:\s+(\d+)/m,
                )[1],
            ) / 1024
    }
    return { cpu, memory }
}

// Each client follows a single browser session, including normal CSRF and asset version checks.
function browser() {
    const agent = new Agent({ keepAlive: true, maxSockets: 1 })
    const cookies = new Map()
    let version
    return async (page, payload) => {
        const html = page === 'dashboard' || page === 'login'
        const headers = {
            Cookie: [...cookies]
                .map(([key, value]) => `${key}=${value}`)
                .join('; '),
        }
        if (payload) {
            headers['Content-Type'] = 'application/json'
            headers.Accept = 'application/json'
            headers['X-XSRF-TOKEN'] = decodeURIComponent(
                cookies.get('XSRF-TOKEN'),
            )
        } else if (!html) {
            headers['X-Inertia'] = 'true'
            headers['X-Inertia-Version'] = version
        }
        const start = performance.now()
        const body = await new Promise((resolve, reject) => {
            const outgoing = request(
                {
                    host: '127.0.0.1',
                    port,
                    path: `/admin/${page}`,
                    agent,
                    headers,
                    method: payload ? 'POST' : 'GET',
                },
                (response) => {
                    const expected =
                        page === 'login' && payload ? [302, 303] : [200]
                    if (!expected.includes(response.statusCode))
                        return reject(
                            new Error(`${page}: HTTP ${response.statusCode}`),
                        )
                    for (const cookie of response.headers['set-cookie'] ?? []) {
                        const [pair] = cookie.split(';')
                        const separator = pair.indexOf('=')
                        cookies.set(
                            pair.slice(0, separator),
                            pair.slice(separator + 1),
                        )
                    }
                    let text = ''
                    response
                        .setEncoding('utf8')
                        .on('data', (chunk) => (text += chunk))
                    response.on('end', () => resolve(text)).on('error', reject)
                },
            )
            outgoing.setTimeout(10000, () =>
                outgoing.destroy(new Error('Timeout')),
            )
            outgoing.on('error', reject).end(payload && JSON.stringify(payload))
        })
        const latency = performance.now() - start
        if (page === 'login') return
        const data = JSON.parse(
            html
                ? body.match(
                      /<script [^>]*data-page="app"[^>]*>(.*?)<\/script>/s,
                  )[1]
                : body,
        )
        if (html) version = data.version
        if (!payload) {
            assert.equal(data.component, 'filament/Page')
            const items = data.props.panel.navigation.flatMap(
                (group) => group.items,
            )
            assert.deepEqual(
                items.map((item) => item.url),
                pages.map((name) => `/admin/${name}`),
            )
            assert.equal(
                items.find((item) => item.active).url,
                `/admin/${page}`,
            )
        }
        return { data, latency, bytes: Buffer.byteLength(body) }
    }
}

const teams = {
    component: 'teams',
    method: 'submit',
    state: {
        teams: ['0'],
        'teams.0.name': 'Engineering',
        'teams.0.members': ['0', '1'],
        'teams.0.members.0.name': 'Ada Lovelace',
        'teams.0.members.0.role': 'lead',
        'teams.0.members.1.name': 'Grace Hopper',
        'teams.0.members.1.role': 'member',
    },
}
const workloads = [
    [
        'dashboard',
        undefined,
        (data) => assert.equal(data.props.page.schema[2].schema.length, 12),
    ],
    [
        'settings',
        undefined,
        (data) => {
            const form = data.props.page.schema[0]
            assert.equal(form.schema.length, 7)
            assert.equal(form.props.state.site_name, 'Filament Demo')
            assert.equal(form.schema[0].schema[2].props.stars, 5)
        },
    ],
    [
        'teams',
        teams,
        (data) => assert.deepEqual(data.submitted.state, teams.state),
    ],
    [
        'projects',
        undefined,
        (data) => {
            const state = data.props.page.schema[0].schema[0].props.state
            assert.equal(state['tasks.0.name'], 'Prepare')
            assert.equal(state['tasks.1.name'], 'Publish')
            assert.equal(state['brief.summary'], 'December release')
        },
    ],
]

const sessions = Array.from({ length: clients }, browser)
for (const visit of sessions) {
    await visit('login')
    await visit('login', { email: 'admin@example.com', password: 'password' })
    for (const page of pages) {
        await visit(page)
    }
    const { data } = await visit('projects', {
        component: 'project',
        method: 'submit',
        state: {
            name: 'Launch',
            tasks: ['first', 'second'],
            'tasks.first.name': 'Prepare',
            'tasks.second.name': 'Publish',
            'brief.summary': 'December release',
        },
    })
    assert.equal(data.submitted.state.name, 'Launch')
}

for (let round = 1; round <= 3; round++) {
    for (const [page, payload, check] of workloads) {
        async function run(count) {
            const samples = []
            await Promise.all(
                sessions.map(async (visit) => {
                    for (let index = 0; index < count; index++) {
                        const sample = await visit(page, payload)
                        check(sample.data)
                        samples.push({
                            latency: sample.latency,
                            bytes: sample.bytes,
                        })
                    }
                }),
            )
            return samples
        }
        await run(10)
        const before = resources()
        const start = performance.now()
        const samples = await run(requests)
        const seconds = (performance.now() - start) / 1000
        const after = resources()
        samples.sort((left, right) => left.latency - right.latency)
        const percentile = (fraction) =>
            samples[Math.ceil(samples.length * fraction) - 1].latency
        console.log(
            JSON.stringify({
                round,
                page,
                clients,
                count: samples.length,
                rps: samples.length / seconds,
                p50: percentile(0.5),
                p95: percentile(0.95),
                bytes:
                    samples.reduce((sum, sample) => sum + sample.bytes, 0) /
                    samples.length,
                cores: (after.cpu - before.cpu) / seconds,
                pss: after.memory,
            }),
        )
    }
}
for (const visit of sessions) {
    const { data } = await visit('teams')
    assert.equal(
        data.props.page.schema[0].schema[0].props.state[
            'teams.0.members.1.name'
        ],
        'Grace Hopper',
    )
}
