import test from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { basename, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync, spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { setTimeout as delay } from 'node:timers/promises';

const root = fileURLToPath(new URL('../../', import.meta.url));
const catalog = JSON.parse(readFileSync(join(root, 'tests/Fixtures/venue-locations.json'), 'utf8'));
const chrome = [process.env.CHROME_PATH, 'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', '/usr/bin/chromium', '/usr/bin/google-chrome',
].find((path) => path && existsSync(path));

async function connect(url) {
    const socket = new WebSocket(url);
    await new Promise((resolve, reject) => {
        socket.addEventListener('open', resolve, { once: true });
        socket.addEventListener('error', reject, { once: true });
    });
    let next = 0;
    const pending = new Map();
    const listeners = new Map();
    socket.addEventListener('message', ({ data }) => {
        const response = JSON.parse(data);
        if (!response.id) { listeners.get(response.method)?.(response.params); return; }
        const request = pending.get(response.id);
        if (!request) return;
        clearTimeout(request.timeout);
        pending.delete(response.id);
        response.error ? request.reject(new Error(response.error.message)) : request.resolve(response.result);
    });
    return {
        send(method, params = {}) {
            return new Promise((resolve, reject) => {
                const id = ++next;
                const timeout = setTimeout(() => { pending.delete(id); reject(new Error('Browser command timed out: ' + method)); }, 10000);
                pending.set(id, { resolve, reject, timeout });
                socket.send(JSON.stringify({ id, method, params }));
            });
        },
        on(method, callback) { listeners.set(method, callback); },
        close() {
            for (const request of pending.values()) { clearTimeout(request.timeout); request.reject(new Error('Test browser closed')); }
            pending.clear();
            socket.close();
        },
    };
}

test('event review confirmation preserves validated setup and submits only once (local fixtures only)', { skip: !chrome, timeout: 120000 }, async (t) => {
    const profile = await mkdtemp(join(tmpdir(), 'racetech-review-confirmation-'));
    const submissions = [];
    let browser, client, html;
    const server = createServer((request, response) => {
        const url = new URL(request.url, 'http://localhost');
        if (url.pathname === '/submission' && request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => { body += chunk; });
            request.on('end', () => {
                submissions.push(body);
                // Exercise real browser serialization, without leaving the
                // synthetic page or writing anything to Laravel/the database.
                response.writeHead(204).end();
            });
            return;
        }
        if (url.pathname === '/') { response.setHeader('Content-Type', 'text/html'); response.end(html); return; }
        if (url.pathname === '/admin/venue-locations') {
            const level = url.searchParams.get('level');
            const parent = url.searchParams.get('parent');
            const parentKey = { cities: 'area_code', barangays: 'city_code' }[level];
            const locations = level === 'barangays' && /^\d{10}$/.test(parent)
                ? JSON.parse(readFileSync(join(root, 'tests/Fixtures', catalog.barangay_directory, parent + '.json'), 'utf8'))
                : catalog[level];
            response.writeHead(200, { 'Content-Type': 'application/json' })
                .end(JSON.stringify({ data: Object.values(locations || {}).filter((row) => !parentKey || row[parentKey] === parent) }));
            return;
        }
        if (url.pathname === '/css/event-review-submit.css' || /^\/js\/[a-z0-9-]+\.js$/.test(url.pathname) || /^\/build\/assets\/[a-zA-Z0-9_-]+\.(css|js)$/.test(url.pathname)) {
            const asset = join(root, 'public', url.pathname);
            if (existsSync(asset)) {
                response.setHeader('Content-Type', asset.endsWith('.css') ? 'text/css' : 'text/javascript');
                response.end(readFileSync(asset)); return;
            }
        }
        response.writeHead(404).end();
    });
    try {
        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
        const origin = 'http://127.0.0.1:' + server.address().port;
        browser = spawn(chrome, ['--headless=new', '--no-first-run', '--no-default-browser-check', '--disable-background-networking',
            '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'], { windowsHide: true, stdio: 'ignore' });
        let startupError, port;
        browser.on('error', (error) => { startupError = error; });
        for (let attempt = 0; attempt < 100; attempt++) {
            if (startupError) throw startupError;
            try { port = (await readFile(join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]; break; }
            catch { await delay(100); }
        }
        assert.ok(port, 'temporary headless browser started');
        const pages = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
        client = await connect(pages.find((page) => page.type === 'page').webSocketDebuggerUrl);
        const errors = [];
        client.on('Runtime.exceptionThrown', ({ exceptionDetails }) => errors.push(exceptionDetails.text));
        client.on('Fetch.requestPaused', ({ requestId, request }) => {
            const allowed = request.url.startsWith(origin + '/');
            client.send(allowed ? 'Fetch.continueRequest' : 'Fetch.failRequest', allowed ? { requestId } : { requestId, errorReason: 'BlockedByClient' })
                .catch((error) => errors.push(error.message));
        });
        await client.send('Runtime.enable');
        await client.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
        const evaluate = async (expression) => {
            const result = await client.send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
            return result.result.value;
        };
        const until = async (condition, description = condition) => {
            for (let attempt = 0; attempt < 100; attempt++) {
                if (await evaluate(condition)) return;
                await delay(50);
            }
            assert.fail('Condition not met: ' + description);
        };
        const click = async (selector) => {
            const point = await evaluate(`(() => {
                const button = document.querySelector(${JSON.stringify(selector)});
                button.scrollIntoView({block:'center'});
                const rect = button.getBoundingClientRect();
                return {x:rect.left + rect.width/2, y:rect.top + rect.height/2};
            })()`);
            await client.send('Input.dispatchMouseEvent', { type: 'mousePressed', button: 'left', clickCount: 1, ...point });
            await client.send('Input.dispatchMouseEvent', { type: 'mouseReleased', button: 'left', clickCount: 1, ...point });
        };
        const submit = '[name="intent"][value="submit"]';
        const dialog = '[data-event-review-confirmation]';
        const confirm = '[data-event-review-confirm]';
        const cancel = '[data-event-review-cancel]';
        const open = () => evaluate(`document.querySelector('${dialog}').open`);
        const load = async (mode) => {
            html = execFileSync('php', ['tests/Js/fixtures/cutoff-duration.php', origin, mode], { cwd: root, encoding: 'utf8', timeout: 20000 });
            await client.send('Page.navigate', { url: origin + '/?mode=' + mode });
            await until("document.readyState === 'complete' && document.querySelector('form')?.dataset.eventReviewSubmitBound === 'true'");
            await until("document.querySelector('[data-venue-mode]')?.value === 'keep' || document.querySelector('[data-venue-barangay]')?.value === '0402103001'");
            await evaluate(`(() => {
                const form = document.querySelector('form');
                form.method = 'POST'; form.action = ${JSON.stringify(origin + '/submission')}; form.enctype = 'multipart/form-data';
                window.fillSetup = () => {
                    const values = {
                        title:'Synthetic confirmation event', description:'Synthetic assembly details',
                        event_date:'2026-12-01', event_end_date:'2026-12-01', registration_deadline:'2026-11-30',
                        start_time:'06:00', end_time:'12:00',
                        'categories[0][category_type]':'open', 'categories[0][distance_option]':'5',
                        'categories[0][scheduled_start_date]':'2026-12-01', 'categories[0][scheduled_end_date]':'2026-12-01',
                        'categories[0][scheduled_start_time]':'06:00', 'categories[0][scheduled_end_time]':'12:00',
                        'categories[0][slot_limit]':'50'
                    };
                    for (const [name, value] of Object.entries(values)) {
                        const field = document.getElementsByName(name)[0];
                        field.value = value; field.dispatchEvent(new Event('change', {bubbles:true}));
                    }
                    for (const name of ['banner_image_upload','categories[0][checkpoint_map_image_upload]']) {
                        const field = document.getElementsByName(name)[0];
                        const transfer = new DataTransfer();
                        transfer.items.add(new File(['synthetic local test bytes'], 'synthetic.png', {type:'image/png'}));
                        field.files = transfer.files; field.dispatchEvent(new Event('change', {bubbles:true}));
                    }
                };
                window.setupSnapshot = () => [...new FormData(form)].map(([key,value]) => [key, value instanceof File ? [value.name,value.size,value.type] : value]);
            })()`);
        };
        const waitForPosts = async (count) => {
            for (let attempt = 0; attempt < 100 && submissions.length < count; attempt++) await delay(50);
            assert.equal(submissions.length, count);
        };

        await load('payment');
        await t.test('invalid setup shows errors before any confirmation and Save Draft remains direct', async () => {
            await click(submit);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.getElementById('title').getAttribute('aria-invalid')"), 'true');
            assert.equal(submissions.length, 0);
            await click('[name="intent"][value="draft"]');
            await waitForPosts(1);
            assert.match(submissions[0], /name="intent"\r\n\r\ndraft/);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.querySelector('form').hasAttribute('aria-busy')"), false);
        });
        await evaluate(`fillSetup(); document.querySelector('[name="payment_choices[]"]').click();
            document.getElementsByName('categories[0][price_amount]')[0].value = '500';
            document.getElementsByName('categories[0][price_amount]')[0].dispatchEvent(new Event('change',{bubbles:true}));`);
        await t.test('Go back and Escape preserve values files and selected payment and restore focus', async () => {
            const before = await evaluate('setupSnapshot()');
            await click(submit);
            assert.equal(await open(), true);
            assert.equal(await evaluate(`document.activeElement.matches('${cancel}')`), true, 'safe action receives initial focus');
            for (let index = 0; index < 3; index++) {
                await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
                await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 });
                assert.equal(await evaluate(`Boolean(document.activeElement.closest('${dialog}'))`), true, 'keyboard focus remains in the modal');
            }
            await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9, modifiers: 8 });
            await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9, modifiers: 8 });
            assert.equal(await evaluate(`Boolean(document.activeElement.closest('${dialog}'))`), true, 'reverse Tab stays in the dialog');
            assert.match(await evaluate("document.getElementById('event-review-confirmation-description').textContent"), /only be published after Admin approval/);
            assert.equal(submissions.length, 1);
            await click(cancel);
            assert.equal(await open(), false);
            assert.equal(await evaluate(`document.activeElement.matches('${submit}')`), true);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            await click(submit);
            await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
            await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27 });
            assert.equal(await open(), false);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            assert.equal(submissions.length, 1);
        });
        await t.test('summary shows the current title and schedule without converting to the device timezone', async () => {
            await client.send('Emulation.setTimezoneOverride', { timezoneId: 'Pacific/Honolulu' });
            const before = await evaluate('setupSnapshot()');
            await click(submit);
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-title]').textContent"), 'Synthetic confirmation event');
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-start]').textContent"), 'Dec 1, 2026 at 6:00 AM');
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-end]').textContent"), 'Dec 1, 2026 at 12:00 PM');
            assert.match(await evaluate("document.querySelector('[data-event-review-summary]').textContent"), /Asia\/Manila/);
            assert.equal(await evaluate(`document.querySelector('${cancel}').textContent.trim()`), 'Go back');
            assert.equal(await evaluate(`document.querySelector('${confirm}').textContent.trim()`), 'Submit for review');
            if (process.env.EVENT_REVIEW_SCREENSHOT_DIR) {
                const directory = resolve(process.env.EVENT_REVIEW_SCREENSHOT_DIR);
                assert.ok(directory.startsWith(resolve(root, 'storage/app/private') + sep));
                await mkdir(directory, { recursive: true });
                for (const [label, width] of [['desktop', 1280], ['mobile', 375]]) {
                    await client.send('Emulation.setDeviceMetricsOverride', { width, height: 850, deviceScaleFactor: 1, mobile: false });
                    const shot = await client.send('Page.captureScreenshot', { format: 'png' });
                    await writeFile(join(directory, label + '.png'), Buffer.from(shot.data, 'base64'));
                }
                await client.send('Emulation.clearDeviceMetricsOverride');
            }
            await click(cancel);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            assert.equal(submissions.length, 1);
        });
        await t.test('reopening refreshes edited values and keeps overnight dates distinct', async () => {
            await evaluate(`document.getElementById('title').value = 'Updated overnight event';
                document.getElementById('end_time').value = '01:00';
                document.getElementById('event_end_date').value = '2026-12-02';`);
            await click(submit);
            assert.equal(await open(), true);
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-title]').textContent"), 'Updated overnight event');
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-end]').textContent"), 'Dec 2, 2026 at 1:00 AM');
            await click(cancel);
            await evaluate('fillSetup()');
            assert.equal(submissions.length, 1);
        });
        await t.test('HTML-looking and long titles remain text and the dialog fits narrow short screens', async () => {
            const title = '<img src=x onerror="window.syntheticSummaryUnsafe=true"> & ' + 'x'.repeat(180);
            await evaluate(`document.getElementById('title').value = ${JSON.stringify(title)}`);
            await click(submit);
            assert.equal(await evaluate("document.querySelector('[data-event-review-summary-title]').textContent"), title);
            assert.equal(await evaluate("!document.querySelector('[data-event-review-summary] img') && !window.syntheticSummaryUnsafe"), true);
            for (const [width, height] of [[320, 800], [375, 480], [1280, 800]]) {
                await client.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
                assert.equal(await evaluate(`(() => {
                    const modal = document.querySelector('${dialog}'); const box = modal.getBoundingClientRect();
                    return box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight
                        && modal.scrollWidth <= modal.clientWidth;
                })()`), true, 'dialog stays within viewport and scrolls vertically instead of overflowing');
                assert.equal(await evaluate(`(() => {
                    const button = document.querySelector('${confirm}'); button.scrollIntoView({block:'nearest'});
                    const box = button.getBoundingClientRect();
                    return box.top >= 0 && box.bottom <= innerHeight;
                })()`), true, 'confirmation remains reachable on a short viewport');
            }
            await client.send('Emulation.clearDeviceMetricsOverride');
            await click(cancel);
            await evaluate('fillSetup()');
            assert.equal(submissions.length, 1);
        });
        await t.test('confirmation revalidates and honors other guards instead of bypassing them', async () => {
            await click(submit);
            await evaluate("document.getElementById('end_time').value = ''");
            await click(confirm);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.getElementById('end_time').getAttribute('aria-invalid')"), 'true');
            assert.equal(submissions.length, 1);
            await evaluate("fillSetup(); window.syntheticBlock = event => { if (event.submitter?.value === 'submit') event.preventDefault(); }; document.querySelector('form').addEventListener('submit', syntheticBlock)");
            await click(submit);
            await click(confirm);
            assert.equal(await evaluate("document.querySelector('form').hasAttribute('aria-busy')"), false, 'another guard can still stop the confirmed attempt');
            assert.equal(submissions.length, 1);
            await evaluate("document.querySelector('form').removeEventListener('submit', syntheticBlock)");
        });
        await t.test('Enter also asks for confirmation and confirmed review serializes once with its intent intact', async () => {
            await evaluate("document.getElementById('title').focus()");
            await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r', unmodifiedText: '\r' });
            await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
            assert.equal(await open(), true);
            await click(confirm);
            await waitForPosts(2);
            assert.match(submissions[1], /name="intent"\r\n\r\nsubmit/);
            assert.match(submissions[1], /name="payment_choices\[\]"\r\n\r\noption:900001:1/);
            assert.match(submissions[1], /name="categories\[0\]\[checkpoint_map_image_upload\]"; filename="synthetic.png"/);
            assert.equal(await evaluate("document.querySelector('form').getAttribute('aria-busy')"), 'true');
            assert.equal(await evaluate(`document.querySelector('${confirm}').disabled`), true);
            assert.equal(await evaluate(`document.querySelector('${submit}').disabled`), false, 'submitter remains serializable');
            assert.equal(await evaluate(`document.querySelector('${submit}').getAttribute('aria-disabled')`), 'true');
            await evaluate(`document.querySelector('${confirm}').click(); document.querySelector('${submit}').click();
                document.querySelector('form').requestSubmit(document.querySelector('${submit}'));
                document.querySelector('form').requestSubmit(document.querySelector('[name="intent"][value="draft"]'));`);
            await delay(100);
            assert.equal(submissions.length, 2, 'repeated clicks and submits cannot create a second request');
        });
        await t.test('back-forward restoration resets the pending UI and Livewire reinitialization does not duplicate it', async () => {
            await evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})); document.dispatchEvent(new Event('livewire:navigated')); document.dispatchEvent(new Event('livewire:navigated'));");
            assert.equal(await evaluate("document.querySelector('form').hasAttribute('aria-busy')"), false);
            assert.equal(await evaluate(`document.querySelector('${confirm}').disabled`), false);
            assert.equal(await evaluate(`document.querySelector('${submit}').textContent.trim()`), 'Submit for Review');
            await click(submit);
            assert.equal(await open(), true);
            assert.equal(await evaluate("document.querySelectorAll('dialog[open]').length"), 1);
            await click(cancel);
            await evaluate("document.querySelector('form').requestSubmit()");
            assert.equal(await open(), true, 'programmatic submission without a submitter still asks for confirmation');
            await click(cancel);
        });
        await load('schedule-conflict');
        await evaluate('fillSetup()');
        await t.test('manager sees a safe schedule warning before submit and conflicting click Enter and requestSubmit never open confirmation', async () => {
            const warning = '[data-event-manager-availability]';
            await until(`!document.querySelector('${warning}').classList.contains('hidden')`);
            const message = await evaluate("document.getElementById('manager-availability-message').textContent");
            assert.match(message, /Synthetic booked event/);
            assert.match(message, /8:00 AM to 10:00 AM/);
            assert.equal(await evaluate("document.querySelector('[name=manager_id]') === null"), true);
            assert.equal(await evaluate(`document.querySelector('${warning} img') === null && !window.syntheticScheduleUnsafe`), true);
            const before = await evaluate('setupSnapshot()');
            await click(submit);
            assert.equal(await open(), false);
            assert.equal(await evaluate('document.activeElement.id'), 'event_date');
            assert.equal(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            await evaluate("document.querySelector('form').requestSubmit(); document.getElementById('title').focus()");
            await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r', unmodifiedText: '\r' });
            await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
            assert.equal(await open(), false);
            assert.equal(submissions.length, 2);
            assert.deepEqual(await evaluate('setupSnapshot()'), before, 'all entered values and selected files are retained');
        });
        await t.test('same-day non-overlap clears the warning and normal confirmation remains available', async () => {
            await evaluate(`for (const name of ['end_time','categories[0][scheduled_end_time]']) {
                const field = document.getElementsByName(name)[0]; field.value = '08:00'; field.dispatchEvent(new Event('input',{bubbles:true}));
            }`);
            await until("document.querySelector('[data-event-manager-availability]').classList.contains('hidden')");
            assert.notEqual(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            await click(submit);
            assert.equal(await open(), true);
            await click(cancel);
            assert.equal(submissions.length, 2);
        });
        await t.test('confirmation rechecks a schedule changed without input events and cannot override the overlap', async () => {
            await click(submit);
            assert.equal(await open(), true);
            await evaluate("document.getElementById('end_time').value = '12:00'");
            await click(confirm);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            assert.equal(submissions.length, 2);
        });
        await t.test('late server booking errors point to visible schedule fields and clear when edited', async () => {
            await load('schedule-server-error');
            assert.equal(await evaluate("document.querySelector('[data-event-error-field=manager_id]').getAttribute('href')"), '#event_date');
            assert.equal(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            await evaluate("const field=document.getElementById('event_date'); field.value='2026-12-02'; field.dispatchEvent(new Event('change',{bubbles:true}))");
            await until("document.querySelector('[data-event-errors]').hidden");
            assert.notEqual(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
        });
        for (const [mode, revision] of [['saved-empty', false], ['confirmation-revision', true], ['confirmation-reactivation', true]]) {
            await t.test(mode + ' uses the right copy and works at narrow widths', async () => {
                await load(mode);
                await evaluate('fillSetup()');
                await click(submit);
                assert.equal(await open(), true);
                assert.match(await evaluate("document.getElementById('event-review-confirmation-title').textContent"), revision ? /Submit changes for review/ : /Submit event for review/);
                if (mode === 'confirmation-reactivation') {
                    assert.match(await evaluate("document.getElementById('event-review-confirmation-description').textContent"), /original event stays Cancelled and closed until Admin approves reactivation/);
                } else if (revision) assert.match(await evaluate("document.getElementById('event-review-confirmation-description').textContent"), /published event will stay unchanged/);
                for (const width of [320, 375, 1280]) {
                    await client.send('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: false });
                    assert.equal(await evaluate(`(() => { const box = document.querySelector('${dialog}').getBoundingClientRect(); return box.left >= 0 && box.right <= innerWidth && box.bottom <= innerHeight; })()`), true);
                }
                await click(cancel);
                await client.send('Emulation.clearDeviceMetricsOverride');
            });
        }
        await t.test('older-browser fallback still requires a decision and retains review intent', async () => {
            await load('confirmation-revision');
            await evaluate('fillSetup()');
            await evaluate(`document.querySelector('${dialog}').showModal = undefined; window.fallbackMessages = [];
                window.confirm = message => { fallbackMessages.push(message); return false; };
                document.querySelector('form').requestSubmit();`);
            assert.equal(submissions.length, 2);
            assert.equal(await open(), false);
            assert.match(await evaluate('fallbackMessages[0]'), /published event will stay unchanged/);
            assert.match(await evaluate('fallbackMessages[0]'), /Synthetic confirmation event/);
            assert.match(await evaluate('fallbackMessages[0]'), /Dec 1, 2026 at 6:00 AM/);
            assert.match(await evaluate('fallbackMessages[0]'), /Asia\/Manila/);
            await evaluate("window.fallbackConfirmCount = 0; window.confirm = () => { fallbackConfirmCount++; return true; }; document.querySelector('form').requestSubmit(); document.querySelector('form').requestSubmit()");
            await waitForPosts(3);
            assert.equal(await evaluate('fallbackConfirmCount'), 1);
            assert.match(submissions[2], /name="intent"\r\n\r\nsubmit/);
            assert.match(submissions[2], /name="review_version"\r\n\r\n0/);
        });
        // Dates use the frozen Laravel clock, even when this browser is in a
        // different timezone and its real wall-clock date is unrelated.
        await client.send('Emulation.setTimezoneOverride', { timezoneId: 'Pacific/Honolulu' });
        const fillFuture = () => evaluate(`(() => {
            fillSetup();
            for (const [name,value] of Object.entries({registration_deadline:'2026-12-01',start_time:'11:00',
                'categories[0][scheduled_start_time]':'11:00'})) {
                const field=document.getElementsByName(name)[0];field.value=value;
                field.dispatchEvent(new Event('input',{bubbles:true}));
            }
        })()`);
        await t.test('new date floor and valid today feedback follow Laravel rather than browser timezone', async () => {
            await load('dates-clock');
            await fillFuture();
            assert.equal(await evaluate("document.getElementById('event_date').min"), '2026-12-01');
            assert.equal(await evaluate("JSON.parse(document.querySelector('[data-event-submission-clock]').textContent).timeZone"), 'Asia/Manila');
            assert.notEqual(await evaluate("document.getElementById('start_time').getAttribute('aria-invalid')"), 'true');
            await click(submit);
            assert.equal(await open(), true, 'today remains usable when the start is upcoming');
            await click(cancel);
        });
        await t.test('past dates warn immediately and block click Enter and requestSubmit without losing setup', async () => {
            const beforePosts = submissions.length;
            await evaluate("{const field=document.getElementById('event_date');field.value='2026-11-30';field.dispatchEvent(new Event('input',{bubbles:true}));}");
            await until("document.getElementById('event_date').getAttribute('aria-invalid') === 'true'");
            assert.equal(await evaluate("document.getElementById('event_date').validity.rangeUnderflow"), true);
            assert.match(await evaluate("document.getElementById('event_date').parentElement.querySelector('[data-event-inline-error]').textContent"), /today or a future event date/);
            const before = await evaluate('setupSnapshot()');
            await click(submit);
            await evaluate("document.querySelector('form').requestSubmit();document.getElementById('title').focus()");
            await client.send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, text: '\r', unmodifiedText: '\r' });
            await client.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 });
            assert.equal(await open(), false);
            assert.equal(submissions.length, beforePosts);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            await evaluate("{const field=document.getElementById('event_date');field.value='2026-12-01';field.dispatchEvent(new Event('change',{bubbles:true}));}");
            await until("document.getElementById('event_date').getAttribute('aria-invalid') !== 'true'");
        });
        await t.test('already-started time warns immediately and confirmation rechecks changes without input events', async () => {
            const beforePosts = submissions.length;
            await evaluate("{const field=document.getElementById('start_time');field.value='10:00';field.dispatchEvent(new Event('change',{bubbles:true}));}");
            await until("document.getElementById('start_time').getAttribute('aria-invalid') === 'true'");
            assert.match(await evaluate("document.getElementById('start_time').parentElement.querySelector('[data-event-inline-error]').textContent"), /future event start time/);
            await click(submit);
            assert.equal(await open(), false);
            await evaluate("{const field=document.getElementById('start_time');field.value='11:00';field.dispatchEvent(new Event('input',{bubbles:true}));}");
            await click(submit);
            assert.equal(await open(), true);
            await evaluate("document.getElementById('start_time').value='10:00'");
            const before = await evaluate('setupSnapshot()');
            await click(confirm);
            assert.equal(await open(), false);
            assert.equal(submissions.length, beforePosts);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            assert.equal(await evaluate('document.activeElement.id'), 'start_time');
        });
        await t.test('historical reviewed revisions retain old dates and can still save privately', async () => {
            await load('dates-history');
            assert.equal(await evaluate("document.getElementById('event_date').hasAttribute('min')"), false);
            assert.equal(await evaluate("document.getElementById('event_date').value"), '2026-11-29');
            assert.notEqual(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            await fillFuture();
            await evaluate(`for (const name of ['event_date','event_end_date','registration_deadline',
                'categories[0][scheduled_start_date]','categories[0][scheduled_end_date]']) {
                const field=document.getElementsByName(name)[0];field.value='2026-11-29';field.dispatchEvent(new Event('change',{bubbles:true}));
            }`);
            await click(submit);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            const before = await evaluate('setupSnapshot()');
            const beforePosts = submissions.length;
            await click('[name="intent"][value="draft"]');
            await waitForPosts(beforePosts + 1);
            assert.match(submissions.at(-1), /name="intent"\r\n\r\ndraft/);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            assert.equal(await open(), false);
        });
        await t.test('a long-open form advances the date floor without rewriting input and Save Draft bypasses it', async () => {
            await load('dates-clock');
            await fillFuture();
            await click(submit);
            assert.equal(await open(), true);
            const before = await evaluate('setupSnapshot()');
            await evaluate(`const actualNow=performance.now.bind(performance);
                Object.defineProperty(performance,'now',{configurable:true,value:()=>actualNow()+14*60*60*1000});
                window.dispatchEvent(new Event('focus'));`);
            assert.equal(await evaluate("document.getElementById('event_date').min"), '2026-12-02');
            await click(confirm);
            assert.equal(await open(), false);
            assert.equal(await evaluate("document.getElementById('event_date').getAttribute('aria-invalid')"), 'true');
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
            const beforePosts = submissions.length;
            await click('[name="intent"][value="draft"]');
            await waitForPosts(beforePosts + 1);
            assert.match(submissions.at(-1), /name="intent"\r\n\r\ndraft/);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
        });
        await t.test('moving a server-rejected start to a future date clears its dependent error', async () => {
            await load('dates-server-error');
            assert.equal(await evaluate("document.getElementById('start_time').getAttribute('aria-invalid')"), 'true');
            await evaluate("{const field=document.getElementById('event_date');field.value='2026-12-02';field.dispatchEvent(new Event('input',{bubbles:true}));}");
            await until("document.querySelector('[data-event-errors]').hidden");
            assert.notEqual(await evaluate("document.getElementById('start_time').getAttribute('aria-invalid')"), 'true');
        });
        const setDates = (values) => evaluate(`(() => {
            for (const [name,value] of Object.entries(${JSON.stringify(values)})) {
                const field=document.getElementsByName(name)[0];field.value=value;
                field.dispatchEvent(new Event('input',{bubbles:true}));
            }
        })()`);
        const dateState = (name) => evaluate(`(() => {
            const field=document.getElementsByName(${JSON.stringify(name)})[0];
            return {value:field.value,min:field.min,max:field.max,underflow:field.validity.rangeUnderflow,
                overflow:field.validity.rangeOverflow,invalid:field.getAttribute('aria-invalid') === 'true'};
        })()`);
        await t.test('all four calendars constrain new dates and invalid deadlines and end dates warn without rewriting', async () => {
            await load('dates-clock');
            for (const name of ['event_end_date','registration_deadline','categories[0][scheduled_start_date]','categories[0][scheduled_end_date]']) {
                assert.equal((await dateState(name)).min, '2026-12-01');
                assert.equal((await dateState(name)).max, '');
            }
            await fillFuture();
            await setDates({event_date:'2026-12-03',event_end_date:'2026-12-05',registration_deadline:'2026-12-03',
                'categories[0][scheduled_start_date]':'2026-12-03','categories[0][scheduled_end_date]':'2026-12-05'});
            assert.equal((await dateState('event_end_date')).min, '2026-12-03');
            assert.equal((await dateState('registration_deadline')).max, '2026-12-03');
            for (const [value,flag] of [['2026-11-30','underflow'],['2026-12-04','overflow']]) {
                await setDates({registration_deadline:value});
                const state = await dateState('registration_deadline');
                assert.equal(state.value, value);
                assert.equal(state[flag], true);
                assert.equal(state.invalid, true);
                await click(submit);
                assert.equal(await open(), false);
            }
            await setDates({registration_deadline:'2026-12-03',event_end_date:'2026-12-02'});
            assert.equal((await dateState('registration_deadline')).invalid, false);
            assert.equal((await dateState('event_end_date')).underflow, true);
            assert.equal((await dateState('event_end_date')).invalid, true);
            const before = await evaluate('setupSnapshot()');
            const beforePosts = submissions.length;
            await click('[name="intent"][value="draft"]');
            await waitForPosts(beforePosts + 1);
            assert.match(submissions.at(-1), /name="intent"\r\n\r\ndraft/);
            assert.deepEqual(await evaluate('setupSnapshot()'), before);
        });
        await t.test('category dates stay within a multi-day event and end follows that category gun start', async () => {
            await load('dates-clock');
            await fillFuture();
            await setDates({event_date:'2026-12-03',event_end_date:'2026-12-05',
                'categories[0][scheduled_start_date]':'2026-12-04','categories[0][scheduled_end_date]':'2026-12-05'});
            const gun = 'categories[0][scheduled_start_date]';
            const end = 'categories[0][scheduled_end_date]';
            assert.deepEqual([(await dateState(gun)).min,(await dateState(gun)).max], ['2026-12-03','2026-12-05']);
            assert.deepEqual([(await dateState(end)).min,(await dateState(end)).max], ['2026-12-04','2026-12-05']);
            for (const [name,value,flag] of [[gun,'2026-12-02','underflow'],[gun,'2026-12-06','overflow'],
                [end,'2026-12-03','underflow'],[end,'2026-12-06','overflow']]) {
                await setDates({[gun]:'2026-12-04',[end]:'2026-12-05',[name]:value});
                const state = await dateState(name);
                assert.equal(state.value, value);
                assert.equal(state[flag], true);
                assert.equal(state.invalid, true);
                await click(submit);
                assert.equal(await open(), false);
            }
            await setDates({[gun]:'2026-12-04',[end]:'2026-12-05'});
            assert.equal((await dateState(gun)).invalid, false);
            assert.equal((await dateState(end)).invalid, false);
            await click(submit);
            assert.equal(await open(), true);
            await click(cancel);
        });
        await t.test('added categories get current independent bounds and removal leaves remaining dates intact', async () => {
            await click('[data-add-category]');
            assert.deepEqual([(await dateState('categories[1][scheduled_start_date]')).min,
                (await dateState('categories[1][scheduled_start_date]')).max], ['2026-12-03','2026-12-05']);
            assert.equal((await dateState('categories[1][scheduled_end_date]')).min, '2026-12-03');
            await setDates({'categories[1][scheduled_start_date]':'2026-12-05'});
            assert.equal((await dateState('categories[1][scheduled_end_date]')).min, '2026-12-05');
            assert.equal((await dateState('categories[0][scheduled_end_date]')).min, '2026-12-04');
            await click('[data-category-list] > [data-category-row] [data-remove-category]');
            assert.equal(await evaluate("document.querySelectorAll('[data-category-list] > [data-category-row]').length"), 1);
            assert.equal((await dateState('categories[1][scheduled_start_date]')).value, '2026-12-05');
            assert.equal((await dateState('categories[1][scheduled_end_date]')).min, '2026-12-05');
        });
        await t.test('parent date changes flag existing category values and clearing or resetting removes stale limits', async () => {
            await load('dates-clock');
            await fillFuture();
            await setDates({event_date:'2026-12-02',event_end_date:'2026-12-03'});
            for (const name of ['categories[0][scheduled_start_date]','categories[0][scheduled_end_date]']) {
                assert.equal((await dateState(name)).value, '2026-12-01');
                assert.equal((await dateState(name)).underflow, true);
                assert.equal((await dateState(name)).invalid, true);
            }
            await setDates({event_date:'',event_end_date:'','categories[0][scheduled_start_date]':''});
            assert.equal((await dateState('registration_deadline')).max, '');
            assert.equal((await dateState('event_end_date')).min, '2026-12-01');
            assert.deepEqual([(await dateState('categories[0][scheduled_end_date]')).min,
                (await dateState('categories[0][scheduled_end_date]')).max], ['2026-12-01','']);
            await evaluate("document.querySelector('form').reset()");
            assert.equal((await dateState('event_end_date')).invalid, false);
            assert.equal((await dateState('categories[0][scheduled_end_date]')).min, '2026-12-01');
        });
        await t.test('confirmation rechecks dependent dates and category end times before submitting', async () => {
            await load('dates-clock');
            await fillFuture();
            const beforePosts = submissions.length;
            await click(submit);
            assert.equal(await open(), true);
            await evaluate("document.getElementById('registration_deadline').value='2026-12-02'");
            await click(confirm);
            assert.equal(await open(), false);
            assert.equal((await dateState('registration_deadline')).invalid, true);
            await setDates({registration_deadline:'2026-12-01','categories[0][scheduled_end_time]':'11:00'});
            await click(submit);
            assert.equal(await open(), false, 'an end equal to the gun start is not allowed');
            assert.match(await evaluate("document.getElementsByName('categories[0][scheduled_end_time]')[0].parentElement.textContent"), /must be after its gun start/);
            await setDates({'categories[0][scheduled_end_time]':'12:00'});
            await click(submit);
            assert.equal(await open(), true);
            await click(cancel);
            assert.equal(submissions.length, beforePosts);
        });
        assert.deepEqual(errors, []);
    } finally {
        // Graceful protocol shutdown releases Chrome's profile before its
        // ChildProcess handle; kill only our own child if it does not exit.
        if (client && browser?.exitCode === null) await client.send('Browser.close').catch(() => {});
        client?.close();
        if (browser && browser.exitCode === null && browser.signalCode === null) {
            await Promise.race([new Promise((resolve) => browser.once('exit', resolve)), delay(3000)]);
            if (browser.exitCode === null && browser.signalCode === null) {
                browser.kill();
                await Promise.race([new Promise((resolve) => browser.once('exit', resolve)), delay(5000)]);
            }
        }
        server.closeAllConnections();
        await new Promise((resolve) => server.close(resolve));
        const target = resolve(profile);
        assert.ok(target.startsWith(resolve(tmpdir()) + sep) && basename(target).startsWith('racetech-review-confirmation-'));
        await rm(target, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    }
});
