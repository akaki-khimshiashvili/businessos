import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'team-account',
    title: { en: 'Team, account and security', ka: 'გუნდი, ანგარიში და უსაფრთხოება' },
    summary: { en: 'Staff access, login codes, passwords, your data', ka: 'თანამშრომლები, შესვლის კოდები, პაროლი, მონაცემები' },
    articles: [
        {
            id: 'invite',
            q: { en: 'How do I give a staff member access?', ka: 'როგორ მივცე თანამშრომელს წვდომა?' },
            a: { en: 'Invite them and switch on only what they need: orders, chats, products, customers, posts, sales, ads, money, deleting, website. The link works once and for 7 days.', ka: 'მოიწვიეთ და ჩაურთეთ მხოლოდ საჭირო: შეკვეთები, ჩატები, პროდუქტები, მომხმარებლები, პოსტები, აქციები, რეკლამა, ფინანსები, წაშლა, ვებსაიტი. ბმული ერთჯერადია და 7 დღე მოქმედებს.' },
            steps: { en: ['Open {Team} and press {Invite staff}.', 'Choose {Email} or {Mobile phone}.', 'Switch on their access and press {Create invite}.', 'For a phone invite, send them the link on WhatsApp or Viber.'], ka: ['გახსენით {Team} და დააჭირეთ {Invite staff}.', 'აირჩიეთ {Email} ან {Mobile phone}.', 'ჩართეთ წვდომა და დააჭირეთ {Create invite}.', 'ტელეფონით მოწვევისას ბმული გაუგზავნეთ WhatsApp-ით ან Viber-ით.'] },
            link: { route: 'team.index', label: 'Team', can: 'manageTeam' },
        },
        {
            id: 'staff-missing',
            q: { en: 'My staff member cannot see a section.', ka: 'თანამშრომელი რომელიმე განყოფილებას ვერ ხედავს.' },
            a: { en: 'Staff see only what is switched on for them. Changes apply the next time they open a page.', ka: 'თანამშრომელი მხოლოდ ჩართულს ხედავს. ცვლილება გვერდის მომდევნო გახსნისას ამოქმედდება.' },
            steps: { en: ['Open {Team}.', 'Tap the person.', 'Switch on the access they need.'], ka: ['გახსენით {Team}.', 'დააჭირეთ თანამშრომელს.', 'ჩაურთეთ საჭირო წვდომა.'] },
            link: { route: 'team.index', label: 'Team', can: 'manageTeam' },
        },
        {
            id: 'team-full',
            q: { en: 'It says my team is full, or the invite does not work.', ka: 'წერს, რომ გუნდი სავსეა, ან მოწვევა არ მუშაობს.' },
            a: { en: 'Open invites take a seat too. An invite that was used or is older than 7 days no longer works.', ka: 'გამოუყენებელი მოწვევაც ადგილს იკავებს. გამოყენებული ან 7 დღეზე ძველი მოწვევა აღარ მუშაობს.' },
            steps: { en: ['Open {Team}.', 'Cancel an old invite under {Pending invites} or remove a member.', 'Send a new invite, or choose a bigger plan.'], ka: ['გახსენით {Team}.', 'გააუქმეთ ძველი მოწვევა სიაში {Pending invites} ან წაშალეთ წევრი.', 'გაგზავნეთ ახალი მოწვევა, ან აირჩიეთ უფრო დიდი გეგმა.'] },
            link: { route: 'team.index', label: 'Team', can: 'manageTeam' },
        },
        {
            id: 'login-code',
            q: { en: 'The login code does not arrive or does not work.', ka: 'შესვლის კოდი არ მოდის ან არ მუშაობს.' },
            a: { en: 'A new device gets a 6-digit code by email. It works for 5 minutes. A new one can be sent after 60 seconds, at most 5 per hour.', ka: 'ახალ მოწყობილობაზე ელფოსტით 6-ნიშნა კოდი მოდის. 5 წუთი მოქმედებს. ახლის მოთხოვნა 60 წამის შემდეგ შეიძლება, საათში მაქსიმუმ 5.' },
            steps: { en: ['Look in the spam folder.', 'Use only the newest code.', 'Press {Send a new code}.', 'Tick {Trust this device} to skip the code for 30 days.'], ka: ['შეამოწმეთ სპამის საქაღალდე.', 'გამოიყენეთ მხოლოდ ბოლო კოდი.', 'დააჭირეთ {Send a new code}.', 'მონიშნეთ {Trust this device}, რომ 30 დღე კოდი აღარ მოგთხოვოთ.'] },
        },
        {
            id: 'password',
            q: { en: 'I forgot my password, or my account is locked.', ka: 'პაროლი დამავიწყდა ან ანგარიში დაიბლოკა.' },
            a: { en: 'After 10 wrong passwords the account is locked for 15 minutes. Resetting the password works too; the link is valid for 60 minutes.', ka: '10 არასწორი პაროლის შემდეგ ანგარიში 15 წუთით იბლოკება. პაროლის აღდგენაც შეიძლება; ბმული 60 წუთი მოქმედებს.' },
            steps: { en: ['On the login page press {Forgot password?}.', 'Press {Send reset link} and open the email.', 'Choose a new password of at least 8 characters.'], ka: ['შესვლის გვერდზე დააჭირეთ {Forgot password?}.', 'დააჭირეთ {Send reset link} და გახსენით წერილი.', 'აირჩიეთ ახალი პაროლი, მინიმუმ 8 სიმბოლო.'] },
        },
        {
            id: 'lost-device',
            q: { en: 'I lost my phone, or someone else may be signed in.', ka: 'ტელეფონი დავკარგე, ან შესაძლოა სხვა არის შესული ჩემს ანგარიშში.' },
            a: { en: 'Sign out everywhere, then change your password.', ka: 'გამოდით ყველა მოწყობილობიდან, შემდეგ შეცვალეთ პაროლი.' },
            steps: { en: ['Open {Account and security}.', 'Press {Sign out everywhere}.', 'Change your password with {Forgot password?} on the login page.'], ka: ['გახსენით {Account and security}.', 'დააჭირეთ {Sign out everywhere}.', 'პაროლი შეცვალეთ შესვლის გვერდიდან: {Forgot password?}.'] },
            link: { route: 'account', label: 'Account and security' },
        },
        {
            id: 'export-data',
            q: { en: 'How do I download all my shop’s data?', ka: 'როგორ ჩამოვტვირთო მაღაზიის ყველა მონაცემი?' },
            a: { en: 'One file with products, orders, customers, chats and finances.', ka: 'ერთი ფაილი პროდუქტებით, შეკვეთებით, მომხმარებლებით, ჩატებითა და ფინანსებით.' },
            steps: { en: ['Open {Shop details}.', 'Press {Download everything as a file}.'], ka: ['გახსენით {Shop details}.', 'დააჭირეთ {Download everything as a file}.'] },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
        {
            id: 'delete',
            q: { en: 'How do I delete my shop or my account?', ka: 'როგორ წავშალო მაღაზია ან ანგარიში?' },
            a: { en: 'Both are permanent and ask for your password. Deleting the account also deletes the shops you own. Download your data first.', ka: 'ორივე შეუქცევადია და პაროლს ითხოვს. ანგარიშის წაშლა თქვენს მაღაზიებსაც შლის. ჯერ ჩამოტვირთეთ მონაცემები.' },
            steps: { en: ['For the shop: {Shop details}, then {Delete the shop}.', 'For the account: {Account and security}, then {Delete my account}.'], ka: ['მაღაზიისთვის: {Shop details}, შემდეგ {Delete the shop}.', 'ანგარიშისთვის: {Account and security}, შემდეგ {Delete my account}.'] },
            link: { route: 'account', label: 'Account and security' },
        },
        {
            id: 'support',
            q: { en: 'I have a problem that is not listed, or an idea.', ka: 'პრობლემა აქ არ არის, ან იდეა მაქვს.' },
            a: { en: 'Write to us. Each request is a chat: we answer there, you can write back, and either side can close it. Writing in a closed one opens it again.', ka: 'მოგვწერეთ. ყოველი მოთხოვნა ჩატია: იქ გპასუხობთ, შეგიძლიათ ისევ მოგვწეროთ, და ორივე მხარეს შეუძლია მისი დახურვა. დახურულში მიწერა მას თავიდან ხსნის.' },
            steps: { en: ['Open {Help and ideas}.', 'Say what you did, what you expected and what happened.', 'Press {Send}.'], ka: ['გახსენით {Help and ideas}.', 'დაწერეთ, რა გააკეთეთ, რას ელოდით და რა მოხდა.', 'დააჭირეთ {Send}.'] },
            link: { route: 'support.index', label: 'Help and ideas' },
        },
    ],
};

export default section;
