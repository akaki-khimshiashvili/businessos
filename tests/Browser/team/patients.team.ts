import type { Page } from '@playwright/test';
import { expect, PHONE, seed, step, test } from './support/fixtures';
import { runPhp } from './support/php';

interface VisitInput {
    /** From today; negative is the past. */
    days: number;
    time?: string;
    service: string;
    status?: string;
    note?: string;
    price?: number;
    /** Whose visit it is, when not the contact's. */
    patient?: string;
    /** With the other doctor, not the one who can sign in. */
    colleague?: boolean;
}

interface Patient {
    id: number;
    visits: number[];
    doctor: string;
    colleague: string;
}

const SECRET = 'საიდუმლო დიაგნოზი';
const clinic = () => seed().clinic;
let made = 0;

/** A new patient with their visits; cleanUp runs the real nightly deletion of visits older than a month. */
function createPatient(name: string, visits: VisitInput[], cleanUp = false): Patient {
    made += 1;

    return runPhp<Patient>('patients.php', 'create', JSON.stringify({ shopId: clinic().shopId, doctorUserId: clinic().doctor!.id, name, phone: `+99559${String(Date.now() % 1e5).padStart(5, '0')}${String(made).padStart(2, '0')}`, visits, cleanUp }));
}

const left = (id: number): { contact: boolean; visits: number; records: Record<string, unknown>[] } => runPhp('patients.php', 'left', JSON.stringify({ shopId: clinic().shopId, id }));

const section = (page: Page, heading: string) => page.locator('section').filter({ has: page.getByRole('heading', { name: heading, exact: true }) });

test('a month after a visit only the service, the date and the doctor are left on the patient page', async ({ openAs }, testInfo) => {
    const patient = createPatient(
        'ეკა ისტორია',
        [
            { days: -400, service: 'იმპლანტის ჩადგმა', note: SECRET, price: 98700, colleague: true },
            { days: -45, service: 'არხის მკურნალობა', note: SECRET, price: 54300 },
            { days: -40, service: 'არ მოსულა', status: 'no_show' },
            { days: -5, service: 'კონტროლი', note: 'ხელახლა ნახვა', price: 3000 },
            { days: 3, service: 'წმენდა', status: 'confirmed', price: 8000 },
        ],
        true,
    );
    const page = await openAs(clinic().owner.email);
    await page.goto(`/patients/p${patient.id}`);

    const earlier = section(page, 'ადრინდელი სერვისები');
    await expect(earlier.getByRole('listitem')).toHaveCount(2);
    await expect(earlier.getByRole('listitem').first()).toContainText('არხის მკურნალობა');
    await expect(earlier.getByRole('listitem').first()).toContainText(patient.doctor);
    await expect(earlier.getByRole('listitem').last()).toContainText('იმპლანტის ჩადგმა');
    await expect(earlier.getByRole('listitem').last()).toContainText(patient.colleague);
    await expect(earlier.getByRole('link')).toHaveCount(0);
    await expect(section(page, 'წარსული ვიზიტები').getByRole('listitem')).toHaveCount(1);
    await expect(section(page, 'მომავალი ვიზიტები').getByRole('listitem')).toHaveCount(1);
    await step(page, testInfo, 'patient page: coming, recent and earlier');

    // Not only hidden: it is not in the page at all, and not in the database.
    const html = await page.content();
    for (const gone of [SECRET, '98700', '54300', 'არ მოსულა']) {
        expect(html).not.toContain(gone);
    }

    const { records, visits } = left(patient.id);
    expect(visits).toBe(2);
    expect(records).toHaveLength(2);
    expect(Object.keys(records[0]).sort()).toEqual(['customer_id', 'date', 'doctor_id', 'id', 'patient_name', 'service_name', 'shop_id']);

    await page.setViewportSize(PHONE);
    await step(page, testInfo, 'the same page on a phone');
});

test('the doctor sees what was done before, without notes, prices or relatives', async ({ openAs }, testInfo) => {
    const patient = createPatient(
        'ნათია ბერიძე',
        [
            { days: -60, service: 'არხის მკურნალობა', note: SECRET, price: 54300, colleague: true },
            { days: -50, service: 'ნათესავის სერვისი', patient: 'ლუკა ბერიძე' },
            { days: -4, service: 'კონტროლი', note: SECRET, colleague: true },
            { days: 0, time: '23:00', service: 'გათეთრება', status: 'confirmed' },
        ],
        true,
    );
    const page = await openAs(clinic().doctor!.email, PHONE);
    const answer = page.waitForResponse((response) => response.url().includes(`/appointments/${patient.visits[3]}`));
    await page.goto(`/calendar?appointment=${patient.visits[3]}`);
    const sheet = page.getByRole('dialog');
    const done = section(page, 'აქამდე ჩატარებული');

    await expect(done.getByRole('listitem')).toHaveCount(2);
    await expect(done.getByRole('listitem').first()).toContainText('კონტროლი');
    await expect(done.getByRole('listitem').last()).toContainText('არხის მკურნალობა');
    await expect(done.getByRole('listitem').last()).toContainText(patient.colleague);
    await expect(done).toContainText('ამ ნომრით სხვა ადამიანებიც ჩაეწერნენ');
    await expect(sheet.getByRole('link', { name: 'პაციენტის გვერდი' })).toHaveCount(0);
    const body = await (await answer).text();
    await done.scrollIntoViewIfNeeded();
    await step(page, testInfo, 'the doctor’s visit with the history');

    // The greeting of the day waits for the next page instead of covering the visit.
    await expect(page.getByText('გისურვებთ სასიამოვნო დღეს')).toHaveCount(0);
    await page.goto('/calendar');
    await expect(page.getByText('გისურვებთ სასიამოვნო დღეს')).toBeVisible();

    const sent = body;
    for (const hidden of [SECRET, '54300', 'ნათესავის სერვისი', 'ლუკა']) {
        expect(sent).not.toContain(hidden);
    }
});

test('a first visit says nothing was done yet', async ({ openAs }, testInfo) => {
    const patient = createPatient('პირველი ვიზიტი', [{ days: 1, service: 'კონსულტაცია', status: 'confirmed' }]);
    const page = await openAs(clinic().owner.email);
    await page.goto(`/calendar?appointment=${patient.visits[0]}`);

    await expect(section(page, 'აქამდე ჩატარებული')).toContainText('ჯერ არაფერი.');
    await expect(page.getByRole('dialog').getByRole('link', { name: 'პაციენტის გვერდი' })).toBeVisible();
    await step(page, testInfo, 'first visit');
});

test('someone whose visits are all deleted is still found in the list', async ({ openAs }, testInfo) => {
    const patient = createPatient('ძველი პაციენტი', [{ days: -90, service: 'ბჟენი' }], true);
    const page = await openAs(clinic().staff.email);
    await page.goto('/patients');
    await page.getByPlaceholder('ძებნა სახელით ან ტელეფონით').fill('ძველი პაც');

    const row = page.locator('#patient-rows').getByRole('link');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('ბოლო ვიზიტი');
    await expect(row).not.toContainText('00:00');
    await step(page, testInfo, 'search finds them');

    await row.click();
    await expect(page).toHaveURL(new RegExp(`/patients/p${patient.id}$`));
    await expect(section(page, 'ადრინდელი სერვისები')).toContainText('ბჟენი');

    await page.goto('/patients?q=' + encodeURIComponent('ასეთი არავინაა'));
    await expect(page.getByText('ვერაფერი მოიძებნა')).toBeVisible();
    await step(page, testInfo, 'nobody by that name');
});

test('a new visit booked from the patient page is theirs', async ({ openAs }, testInfo) => {
    const patient = createPatient('თამარ ახალი', [{ days: -3, service: 'კონტროლი' }]);
    const page = await openAs(clinic().staff.email);
    await page.goto(`/patients/p${patient.id}`);
    await page.locator('a[href*="customer="]').click();

    const form = page.getByRole('dialog');
    await expect(form.getByLabel('პაციენტის სახელი')).toHaveValue('თამარ ახალი');
    await step(page, testInfo, 'the form knows who it is for');
    await form.locator('input[type=time]').fill('23:30');
    await form.getByRole('button', { name: 'ვიზიტის ჩაწერა' }).click();
    // Outside working hours: the team may book it anyway.
    const anyway = form.getByRole('button', { name: 'მაინც ჩაწერა' });
    await expect(anyway.or(page.getByText('ვიზიტი ჩაწერილია')).first()).toBeVisible();
    if (await anyway.isVisible()) {
        await step(page, testInfo, 'outside working hours it asks first');
        await anyway.click();
    }
    await expect(form).toHaveCount(0);

    await page.goto(`/patients/p${patient.id}`);
    await expect(section(page, 'მომავალი ვიზიტები')).toContainText('23:30');
    expect(left(patient.id).visits).toBe(2);
    await step(page, testInfo, 'the visit is on their page');
});

test('team notes are saved and a colleague reads them', async ({ openAs }, testInfo) => {
    const patient = createPatient('მაკა შენიშვნა', [{ days: -3, service: 'კონტროლი' }]);
    const desk = await openAs(clinic().staff.email);
    await desk.goto(`/patients/p${patient.id}`);
    await expect(desk.getByRole('button', { name: 'ჩანაწერის შენახვა' })).toHaveCount(0);
    await desk.getByLabel('შენიშვნები გუნდისთვის').fill('დილით ურჩევნია');
    await desk.getByRole('button', { name: 'ჩანაწერის შენახვა' }).click();
    await expect(desk.getByText('ჩანაწერი შენახულია.')).toBeVisible();
    await expect(desk.getByRole('button', { name: 'ჩანაწერის შენახვა' })).toHaveCount(0);

    const colleague = await openAs(clinic().owner.email);
    await colleague.goto(`/patients/p${patient.id}`);
    await expect(colleague.getByLabel('შენიშვნები გუნდისთვის')).toHaveValue('დილით ურჩევნია');
    await step(colleague, testInfo, 'the owner reads the note');
});

test('only the owner deletes a patient’s data, and the history goes with it', async ({ openAs }, testInfo) => {
    const patient = createPatient('წასაშლელი პაციენტი', [{ days: -70, service: 'ბჟენი' }], true);
    const desk = await openAs(clinic().staff.email);
    await desk.goto(`/patients/p${patient.id}`);
    await expect(section(desk, 'ადრინდელი სერვისები')).toContainText('ბჟენი');
    await expect(desk.getByRole('button', { name: 'ყველა მონაცემის წაშლა' })).toHaveCount(0);

    const page = await openAs(clinic().owner.email);
    await page.goto(`/patients/p${patient.id}`);
    await page.getByRole('button', { name: 'ყველა მონაცემის წაშლა' }).click();
    await expect(page.getByRole('button', { name: 'ყველაფრის წაშლა' })).toBeVisible();
    await step(page, testInfo, 'it asks before deleting');
    await page.getByRole('button', { name: 'ყველაფრის წაშლა' }).click();

    await expect(page).toHaveURL(/\/patients$/);
    expect(left(patient.id)).toEqual({ contact: false, visits: 0, records: [] });
    await step(page, testInfo, 'back in the list');
});

test('a doctor has no patient list', async ({ openAs }) => {
    const patient = createPatient('დახურული გვერდი', [{ days: -3, service: 'კონტროლი' }]);
    const page = await openAs(clinic().doctor!.email);

    for (const url of ['/patients', `/patients/p${patient.id}`]) {
        expect((await page.goto(url))!.status()).toBe(403);
    }
});
