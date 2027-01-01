import type { Page } from '@playwright/test';
import { chat } from './support/chat';
import { db, expect, holdRequests, PHONE, seed, step, test, type BusinessKey } from './support/fixtures';

const TAKE_OVER = /\/inbox\/\d+\/take-over$/;
const REPLY = /\/inbox\/\d+\/reply$/;
/** "Live": well under the 15 s fallback poll of an open chat. */
const LIVE = { timeout: 5_000 };

const clinic = () => seed().clinic;

async function expectFree(page: Page): Promise<void> {
    await expect(chat.take(page)).toBeVisible(LIVE);
    await expect(chat.box(page)).not.toHaveAttribute('readonly');
}

async function expectMine(page: Page): Promise<void> {
    await expect(chat.bar(page)).toContainText(chat.youAnswer, LIVE);
    await expect(chat.box(page)).not.toHaveAttribute('readonly');
}

async function expectTheirs(page: Page, name: string): Promise<void> {
    await expect(chat.bar(page)).toContainText(chat.answeredBy(name), LIVE);
    await expect(chat.box(page)).toHaveAttribute('readonly', '', LIVE);
    await expect(chat.takeInstead(page)).toBeVisible();
    await expect(chat.finish(page)).toBeDisabled();
    await expect(chat.send(page)).toBeDisabled();
}

test('three people press "I will answer" at the same moment: exactly one gets the chat', async ({ openAs }, testInfo) => {
    const { owner, staff, staff2 } = clinic();
    const id = db.createChat('clinic');
    const people = [
        { person: owner, page: await openAs(owner.email) },
        { person: staff, page: await openAs(staff.email, PHONE) },
        { person: staff2!, page: await openAs(staff2!.email) },
    ];
    const gates: Awaited<ReturnType<typeof holdRequests>>[] = [];

    for (const { page } of people) {
        await chat.open(page, id);
        gates.push(await holdRequests(page, TAKE_OVER));
    }

    await step(people[0].page, testInfo, 'the chat is free for everyone');
    await Promise.all(people.map(({ page }) => chat.take(page).click()));
    await expect.poll(() => gates.map((gate) => gate.count())).toEqual([1, 1, 1]);
    await Promise.all(gates.map((gate) => gate.release()));

    await expect.poll(() => db.chat(id).claimedBy).not.toBeNull();
    const winnerId = db.chat(id).claimedBy;
    const winner = people.find(({ person }) => person.id === winnerId)!;
    expect(winner, 'one of the three has it').toBeDefined();
    await expectMine(winner.page);
    await step(winner.page, testInfo, `winner ${winner.person.name}`);

    for (const { person, page } of people.filter((other) => other !== winner)) {
        await expectTheirs(page, winner.person.name);
        await expect(page.getByText(`ამ ჩატს უკვე პასუხობს ${winner.person.name}.`).first()).toBeVisible();
        await step(page, testInfo, `${person.name} sees who has it`);
    }

    expect(db.chat(id).claimedBy).toBe(winnerId);
});

test('opening a chat to read it does not take it', async ({ openAs }, testInfo) => {
    const { owner, staff } = clinic();
    const id = db.createChat('clinic');
    const desk = await openAs(owner.email);
    const phone = await openAs(staff.email, PHONE);
    await chat.open(desk, id);
    await chat.open(phone, id);

    await expectFree(desk);
    await expectFree(phone);
    await step(phone, testInfo, 'both are reading, nobody has it');
    expect(db.chat(id).claimedBy).toBeNull();
});

test('starting to type takes the chat and locks the colleague live', async ({ openAs }, testInfo) => {
    const { owner, staff } = clinic();
    const id = db.createChat('clinic');
    const desk = await openAs(owner.email);
    const phone = await openAs(staff.email, PHONE);
    await chat.open(desk, id);
    await chat.open(phone, id);

    await chat.box(phone).pressSequentially('გამარჯობა, ხვალ 12 საათზე გელით');

    await expectTheirs(desk, staff.name);
    await step(desk, testInfo, 'the owner is locked without reloading');
    await expectMine(phone);
    await expect(chat.box(phone)).toHaveValue('გამარჯობა, ხვალ 12 საათზე გელით');
    await step(phone, testInfo, 'Ana keeps what she typed');
    expect(db.chat(id).claimedBy).toBe(staff.id);
});

test('two people press send at the same moment: one message goes out, the other text is kept', async ({ openAs }, testInfo) => {
    const { owner, staff } = clinic();
    const id = db.createChat('clinic');
    const people = [
        { person: owner, page: await openAs(owner.email), text: 'მფლობელის პასუხი' },
        { person: staff, page: await openAs(staff.email, PHONE), text: 'ანას პასუხი' },
    ];
    const replies: Awaited<ReturnType<typeof holdRequests>>[] = [];

    for (const { page } of people) {
        await chat.open(page, id);
        // The claim that typing makes never arrives, so both can have a text ready.
        await holdRequests(page, TAKE_OVER);
        replies.push(await holdRequests(page, REPLY));
    }

    for (const { page, text } of people) {
        await chat.box(page).pressSequentially(text);
    }

    expect(db.chat(id).claimedBy).toBeNull();
    await Promise.all(people.map(({ page }) => chat.send(page).click()));
    await expect.poll(() => replies.map((gate) => gate.count())).toEqual([1, 1]);
    await Promise.all(replies.map((gate) => gate.release()));

    await expect.poll(() => db.chat(id).claimedBy).not.toBeNull();
    const winnerId = db.chat(id).claimedBy;
    const winner = people.find(({ person }) => person.id === winnerId)!;
    const loser = people.find((other) => other !== winner)!;

    await expect(chat.refused(loser.page)).toHaveText(`ამ ჩატს უკვე პასუხობს ${winner.person.name}. თქვენი შეტყობინება არ გაიგზავნა.`);
    await expect(chat.box(loser.page)).toHaveValue(loser.text);
    await expect(chat.box(winner.page)).toHaveValue('');
    await step(loser.page, testInfo, `${loser.person.name} is told it was not sent and keeps the text`);
    await step(winner.page, testInfo, `${winner.person.name} sent the only message`);

    const sent = db.chat(id).messages.filter((message) => message.fromShop);
    expect(sent.map((message) => [message.text, message.sentBy])).toEqual([[winner.text, winner.person.name]]);
});

test('"Answer instead" takes the chat over on purpose and locks the first person live', async ({ openAs }, testInfo) => {
    const { staff, staff2 } = clinic();
    const id = db.createChat('clinic');
    const phone = await openAs(staff.email, PHONE);
    const desk = await openAs(staff2!.email);
    await chat.open(phone, id);
    await chat.open(desk, id);
    await chat.take(phone).click();
    await expectTheirs(desk, staff.name);

    await chat.takeInstead(desk).click();
    const question = desk.getByRole('alertdialog').or(desk.getByRole('dialog'));
    await expect(question).toContainText(staff.name);
    await step(desk, testInfo, 'Luka is asked to confirm taking over');
    await question.getByRole('button', { name: 'მე ვუპასუხებ მის ნაცვლად', exact: true }).click();

    await expectMine(desk);
    await expectTheirs(phone, staff2!.name);
    await step(phone, testInfo, 'Ana is locked live');
    expect(db.chat(id).claimedBy).toBe(staff2!.id);
});

test('releasing a chat frees it live for the colleague', async ({ openAs }, testInfo) => {
    const { owner, staff } = clinic();
    const id = db.createChat('clinic');
    const desk = await openAs(owner.email);
    const phone = await openAs(staff.email, PHONE);
    await chat.open(desk, id);
    await chat.open(phone, id);
    await chat.take(desk).click();
    await expectTheirs(phone, owner.name);

    await chat.release(desk).click();

    await expectFree(phone);
    await step(phone, testInfo, 'Ana can take it again');
    await expectFree(desk);
    expect(db.chat(id).claimedBy).toBeNull();
});

test('one person holds three chats; colleagues see her name and cannot finish them', async ({ openAs }, testInfo) => {
    const { staff, staff2 } = clinic();
    db.clearChats('clinic');
    const ids = ['მარიამ ბერიძე', 'გიორგი ლომიძე', 'ლელა კაპანაძე'].map((buyer) => db.createChat('clinic', { buyer }));
    const phone = await openAs(staff.email, PHONE);

    for (const id of ids) {
        await chat.open(phone, id);
        await chat.take(phone).click();
        await expectMine(phone);
    }

    await phone.goto('/inbox?section=mine');
    const cards = phone.locator('#chat-cards > li');
    await expect(cards).toHaveCount(3);
    await expect(phone.getByRole('navigation', { name: 'განყოფილებები' }).getByRole('button', { name: /ჩემი ჩატები/ })).toContainText('3');
    await expect(cards.getByRole('button', { name: 'დასრულება' })).toHaveCount(3);
    await step(phone, testInfo, 'Ana has three chats under My chats');

    const desk = await openAs(staff2!.email);
    await desk.goto('/inbox?section=questions');
    const theirs = desk.locator('#chat-cards > li');
    await expect(theirs).toHaveCount(3);

    for (const card of await theirs.all()) {
        await expect(card).toContainText(`პასუხობს ${staff.name}`);
        await expect(card.getByRole('button', { name: 'დასრულება' })).toHaveCount(0);
        await expect(card.getByRole('button', { name: 'მე ვუპასუხებ' })).toHaveCount(0);
    }

    await step(desk, testInfo, 'Luka sees her name on each card and no done button');
});

test('finishing a chat frees it, and the next buyer message is for anyone', async ({ openAs }, testInfo) => {
    const { staff, staff2 } = clinic();
    const id = db.createChat('clinic');
    const phone = await openAs(staff.email, PHONE);
    await chat.open(phone, id);
    await chat.take(phone).click();
    await expectMine(phone);

    await chat.finish(phone).click();
    await expect(phone).toHaveURL(/\/inbox(\?.*)?$/);
    await expect.poll(() => db.chat(id).status).toBe('done');
    expect(db.chat(id).claimedBy).toBeNull();

    db.buyerWrites(id);
    const desk = await openAs(staff2!.email);
    await chat.open(desk, id);
    await expectFree(desk);
    await step(desk, testInfo, 'free for anyone after the buyer writes again');
    expect(db.chat(id)).toMatchObject({ status: 'open', claimedBy: null });
});

test('a claim older than 12 hours lapses and a colleague can answer', async ({ openAs }, testInfo) => {
    const { staff, staff2 } = clinic();
    const id = db.createChat('clinic');
    const phone = await openAs(staff.email, PHONE);
    await chat.open(phone, id);
    await chat.take(phone).click();
    await expectMine(phone);
    await phone.goto('/inbox');
    db.ageClaim(id, 13);

    const desk = await openAs(staff2!.email);
    await chat.open(desk, id);
    await expectFree(desk);
    await step(desk, testInfo, 'the 13 hour old claim no longer holds');
    await chat.box(desk).fill('ბოდიში დაგვიანებისთვის');
    await chat.send(desk).click();

    await expect.poll(() => db.chat(id).messages.filter((message) => message.fromShop).map((message) => message.sentBy)).toEqual([staff2!.name]);
    expect(db.chat(id).claimedBy).toBe(staff2!.id);
    await expectMine(desk);
    await step(desk, testInfo, 'Luka answered and has it now');
});

test('removing the Chats permission frees that person’s chats', async ({ openAs }, testInfo) => {
    const { owner, staff, staff2 } = clinic();
    const id = db.createChat('clinic');
    const phone = await openAs(staff.email, PHONE);
    const desk = await openAs(staff2!.email);
    await chat.open(phone, id);
    await chat.take(phone).click();
    await expectMine(phone);
    await chat.open(desk, id);
    await expectTheirs(desk, staff.name);

    try {
        const team = await openAs(owner.email);
        await team.goto('/team');
        await team.getByRole('button', { name: new RegExp(staff.name) }).click();
        const sheet = team.getByRole('dialog');
        const chats = sheet.getByRole('switch', { name: /^ჩატ/ });
        await expect(chats).toBeChecked();
        // The real switch is drawn over a hidden checkbox: the whole row is what people tap.
        await sheet.locator('label', { has: team.getByRole('switch', { name: /^ჩატ/ }) }).click();
        await expect(chats).not.toBeChecked();
        await step(team, testInfo, 'the owner switches Chats off for Ana');
        await sheet.getByRole('button', { name: 'შენახვა', exact: true }).click();
        await expect(sheet).toBeHidden();

        await expectFree(desk);
        await step(desk, testInfo, 'Luka’s open chat is free again');
        expect(db.chat(id).claimedBy).toBeNull();
    } finally {
        db.resetPermissions('clinic', staff.id);
    }
});

test('an owner who works alone sees nothing about claiming', async ({ openAs }, testInfo) => {
    const { owner } = seed().solo;
    const id = db.createChat('solo');
    const page = await openAs(owner.email);
    await chat.open(page, id);

    const expectNoClaiming = async (): Promise<void> => {
        await expect(chat.take(page)).toHaveCount(0);
        await expect(chat.release(page)).toHaveCount(0);
        await expect(page.getByText(chat.youAnswer)).toHaveCount(0);
        await expect(page.getByText('ამ ჩატს ჯერ არავინ პასუხობს')).toHaveCount(0);
    };

    await expectNoClaiming();
    await chat.box(page).pressSequentially('გამარჯობა');
    await expectNoClaiming();
    await step(page, testInfo, 'typing alone, no claim bar');
    await chat.send(page).click();
    await expect.poll(() => db.chat(id).messages.filter((message) => message.fromShop).length).toBe(1);
    await expectNoClaiming();

    await page.goto('/inbox');
    await expect(page.locator('#chat-cards > li').first()).toBeVisible();
    await expect(page.getByText('ჩემი ჩატები')).toHaveCount(0);
    await expect(chat.take(page)).toHaveCount(0);
    await step(page, testInfo, 'no My chats and no claim buttons in the list');
});

for (const business of ['clinic', 'shop', 'responder', 'appointments'] satisfies BusinessKey[]) {
    test(`${business}: the owner takes a chat and staff see the name`, async ({ openAs }, testInfo) => {
        const { owner, staff } = seed()[business];
        const id = db.createChat(business);
        const desk = await openAs(owner.email);
        const phone = await openAs(staff.email, PHONE);
        await chat.open(desk, id);
        await chat.open(phone, id);

        await chat.take(desk).click();

        await expectMine(desk);
        await expectTheirs(phone, owner.name);
        await step(desk, testInfo, `${business} owner has the chat`);
        await step(phone, testInfo, `${business} staff see the owner's name`);
        expect(db.chat(id).claimedBy).toBe(owner.id);
    });
}

test('an order made from a claimed chat finishes it, and afterwards nobody has it', async ({ openAs }, testInfo) => {
    const { owner, staff } = seed().shop;
    const id = db.createChat('shop', { withItem: true, text: 'ეს მინდა, თბილისში, რუსთაველის 1' });
    const desk = await openAs(owner.email);
    await chat.open(desk, id);
    await chat.take(desk).click();
    await expectMine(desk);

    await desk.getByRole('link', { name: 'შეკვეთის შექმნა' }).click();
    await expect(desk).toHaveURL(/\/orders\/new\?chat=/);
    await step(desk, testInfo, 'order form filled from the chat');
    await desk.getByRole('button', { name: 'შეკვეთის შენახვა' }).click();
    await expect(desk).toHaveURL(/\/orders\/\d+$/);
    await step(desk, testInfo, 'order saved');
    expect(db.chat(id).status).toBe('done');
    expect.soft(db.chat(id).claimedBy, 'a finished chat keeps no claim').toBeNull();

    db.buyerWrites(id, 'მადლობა, როდის მივიღებ?');
    const phone = await openAs(staff.email, PHONE);
    await chat.open(phone, id);
    await step(phone, testInfo, 'the buyer wrote again after the order');
    expect(db.chat(id)).toMatchObject({ status: 'open', claimedBy: null });
    await expectFree(phone);
});

test('"I will answer" from a stale page does not claim a chat a colleague has just finished', async ({ openAs }, testInfo) => {
    const { owner, staff } = clinic();
    const id = db.createChat('clinic');
    const desk = await openAs(owner.email);
    const phone = await openAs(staff.email, PHONE);
    await chat.open(phone, id);
    await chat.open(desk, id);
    const gate = await holdRequests(phone, TAKE_OVER);
    await chat.take(phone).click();
    await expect.poll(() => gate.count()).toBe(1);

    await chat.finish(desk).click();
    await expect.poll(() => db.chat(id).status).toBe('done');
    await step(phone, testInfo, 'Ana has pressed, the owner has just finished');

    const answered = phone.waitForResponse(TAKE_OVER);
    await gate.release();
    await answered;
    await expect(phone.getByRole('button', { name: 'ხელახლა გახსნა' })).toBeVisible();
    await step(phone, testInfo, 'what Ana sees afterwards');

    expect(db.chat(id)).toMatchObject({ status: 'done', claimedBy: null });
    await expect.soft(phone.getByText('ამ ჩატს ახლა თქვენ პასუხობთ'), 'no "you are answering" message for a finished chat').toHaveCount(0);
});
