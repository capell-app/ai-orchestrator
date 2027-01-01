import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const repository = fileURLToPath(new URL('../../../../', import.meta.url))
const read = (path) => readFileSync(repository + path, 'utf8')
const render = (session) =>
    JSON.parse(
        execFileSync(
            process.env.PHP_BINARY ?? 'php',
            [
                'packages/ai-orchestrator/tests/Support/render-assistant.php',
                session,
            ],
            { cwd: repository, encoding: 'utf8' },
        ),
    )
const styles = read(
    'packages/ai-orchestrator/resources/css/ai-orchestrator.css',
)

let browser
let parts
before(async () => {
    parts = { first: render('first'), second: render('second') }
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

/** A screen of the admin with the assistant, as one sign-in gets it. `server` stands in for Livewire. */
const screen = (
    session,
    server,
    apart = '',
) => `<!doctype html><html><head><style>${styles}
    [x-cloak] { display: none !important; }</style></head><body>
    ${parts[session].button}
    <form method="post" action="/admin/logout"><button>Sign out</button></form>
    <form method="post" action="/admin/other"><button>Other</button></form>
    <script>${parts[session].script}
        const original = window.capellAssistant
        window.capellAssistant = (words) => ({ ...original({ ...words, apart: '${apart}' }), pollAfter: 20 })
        window.calls = []
        const server = ${JSON.stringify(server)}
        document.addEventListener('alpine:init', () => {
            window.Alpine.magic('wire', () => ({
                async $call(name, ...given) {
                    window.calls.push([name, ...given])
                    if (name === 'askAssistant') return { id: 41 }
                    if (name === 'readAssistantAnswer') return server ?? { waiting: true }
                },
            }))
        })
    </script>
    ${parts[session].panel}
    <script>${read('vendor/livewire/livewire/dist/livewire.js')}</script>
    <script>window.Alpine.start()</script>
</body></html>`

const answer = {
    answer: 'It is under Pages.',
    suggestions: [],
    places: [
        {
            title: 'Contact',
            about: 'Pages',
            url: '/admin/pages/7/edit',
            isNamed: true,
        },
    ],
    nothingFound: false,
}

/** A tab with addresses of its own, because a tab keeps things for each address. */
const openTab = async (t) => {
    const context = await browser.newContext({
        viewport: { width: 1280, height: 800 },
    })
    t.after(() => context.close())
    const page = await context.newPage()
    const pages = {}

    await page.route('http://admin.test/**', (route) => {
        const { pathname } = new URL(route.request().url())

        return route.fulfill({
            contentType: 'text/html',
            body: pages[pathname] ?? '<!doctype html><title>Nothing</title>',
        })
    })

    return {
        page,
        pages,
        open: (path) => page.goto(`http://admin.test${path}`),
    }
}

const panel = (page) => page.locator('[data-capell-assistant="admin"]')
const button = (page) => page.locator('[data-capell-assistant-button="admin"]')
const kept = (page) =>
    page.evaluate(() => JSON.stringify({ ...sessionStorage, ...localStorage }))
const ask = async (page, question) => {
    await button(page).click()
    await panel(page).locator('textarea').fill(question)
    await page.keyboard.press('Enter')
}

test('the conversation goes along to the next screen, and a place that was found opens', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/pages/7/edit'] = screen('first', answer)
    await open('/admin')
    await ask(page, 'Where is the contact page?')
    await panel(page).getByRole('link', { name: 'Open: Contact' }).click()
    await page.waitForURL('**/admin/pages/7/edit')

    await panel(page).getByText('Where is the contact page?').waitFor()
    await panel(page).getByText('It is under Pages.').waitFor()
    assert.equal(await page.evaluate(() => localStorage.length), 0)
})

test('an answer that was on its way comes on the next screen', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', null)
    pages['/admin/pages'] = screen('first', answer)
    await open('/admin')
    await ask(page, 'Where is the contact page?')
    await page.waitForFunction(() => window.calls.length > 1)
    await open('/admin/pages')

    await panel(page).getByText('It is under Pages.').waitFor()
    assert.deepEqual(await page.evaluate(() => window.calls), [
        ['readAssistantAnswer', 41],
    ])
})

test('signing out takes the conversation out of the tab, and no other form does', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    await open('/admin')
    await ask(page, 'About the takeover')
    await panel(page).getByText('It is under Pages.').waitFor()
    await page.getByRole('button', { name: 'Other' }).click()
    await page.waitForURL('**/admin/other')
    assert.match(await kept(page), /takeover/)

    await open('/admin')
    await page.getByRole('button', { name: 'Sign out' }).click()
    await page.waitForURL('**/admin/logout')
    assert.doesNotMatch(await kept(page), /takeover/)
})

test('the sign-in screen clears the tab after a session that ran out', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/login'] =
        `<!doctype html><script>${parts.first.forget}</script>`
    await open('/admin')
    await ask(page, 'About the takeover')
    await panel(page).getByText('It is under Pages.').waitFor()
    await open('/admin/login')

    assert.doesNotMatch(await kept(page), /takeover/)
})

test('the next person in the same tab sees nothing of the one before', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/next'] = screen('second', answer)
    await open('/admin')
    await ask(page, 'About the takeover')
    await panel(page).getByText('It is under Pages.').waitFor()
    await open('/admin/next')
    await button(page).click()

    assert.doesNotMatch(await panel(page).textContent(), /takeover/)
    assert.doesNotMatch(await kept(page), /takeover/)
})

test('a screen without the button has no assistant that opens by itself', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/editor'] = screen('first', answer).replace(
        parts.first.button,
        '',
    )
    await open('/admin')
    await ask(page, 'Where?')
    await panel(page).getByText('It is under Pages.').waitFor()
    await open('/admin/editor')
    await page.waitForFunction(() => window.Alpine)

    assert.equal(await panel(page).isVisible(), false)
})

test('words that were not sent yet go along to the next screen', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/pages'] = screen('first', answer)
    await open('/admin')
    await button(page).click()
    await panel(page).locator('textarea').fill('A long question, half')
    await open('/admin/pages')

    await page.waitForFunction(() => window.Alpine)
    assert.equal(
        await panel(page).locator('textarea').inputValue(),
        'A long question, half',
    )
})

test('the name of a customer that was found does not go out with the next question', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', {
        ...answer,
        places: [
            ...answer.places,
            {
                title: 'Berta Lindqvist',
                about: 'Contacts',
                url: '/admin/contacts/3',
                isNamed: false,
            },
        ],
    })
    await open('/admin')
    await ask(page, 'Where?')
    await panel(page).getByText('Berta Lindqvist').waitFor()
    await panel(page).locator('textarea').fill('And now?')
    await page.keyboard.press('Enter')
    await page.waitForFunction(
        () =>
            window.calls.filter(([name]) => name === 'askAssistant').length ===
            2,
    )

    const sent = JSON.stringify(await page.evaluate(() => window.calls))
    assert.match(sent, /Contact/)
    assert.doesNotMatch(sent, /Lindqvist/)
})

test('what was said elsewhere stays out where contact details go out unhidden', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', answer)
    pages['/admin/site'] = screen('first', answer, '7')
    await open('/admin')
    await ask(page, 'About the takeover')
    await panel(page).getByText('It is under Pages.').waitFor()
    await open('/admin/site')
    await panel(page).locator('textarea').fill('And here?')
    await page.keyboard.press('Enter')
    await page.waitForFunction(() => window.calls.length > 0)

    assert.deepEqual(await page.evaluate(() => window.calls[0]), [
        'askAssistant',
        'And here?',
        [],
    ])
})

test('where a change goes is not said with the next question, on this screen or another', async (t) => {
    const { page, pages, open } = await openTab(t)
    pages['/admin'] = screen('first', {
        ...answer,
        places: [],
        changes: [
            {
                mark: 't2.title',
                label: 'Redundancies 2027: Heading',
                old: 'What we plan',
                text: 'Our plans',
            },
        ],
    })
    pages['/admin/pages'] = screen('first', answer)
    const sent = async () =>
        JSON.stringify(
            await page.evaluate(() =>
                window.calls.filter(([name]) => name === 'askAssistant'),
            ),
        )
    await open('/admin')
    await ask(page, 'A shorter heading, please')
    await panel(page).getByText('It is under Pages.').waitFor()
    await panel(page).locator('textarea').fill('Shorter still')
    await page.keyboard.press('Enter')
    await page.waitForFunction(
        () =>
            window.calls.filter(([name]) => name === 'askAssistant').length ===
            2,
    )
    assert.match(await sent(), /Our plans/)
    assert.doesNotMatch(await sent(), /Redundancies/)
    // The next question is taken only once this one has its answer.
    await panel(page).getByText('It is under Pages.').nth(1).waitFor()

    await open('/admin/pages')
    await panel(page).getByText('It is under Pages.').first().waitFor()
    await panel(page).locator('textarea').fill('And now?')
    await page.keyboard.press('Enter')
    await page.waitForFunction(() =>
        window.calls.some(([name]) => name === 'askAssistant'),
    )
    assert.match(await sent(), /Our plans/)
    assert.doesNotMatch(await sent(), /Redundancies/)
})
