import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'accounts',
    title: { en: 'Instagram, Facebook and WhatsApp', ka: 'Instagram, Facebook და WhatsApp' },
    summary: { en: 'Connecting accounts and fixing a lost connection', ka: 'ანგარიშების დაკავშირება და გაწყვეტილი კავშირის აღდგენა' },
    articles: [
        {
            id: 'connect',
            q: { en: 'How do I connect Instagram and Facebook?', ka: 'როგორ დავაკავშირო Instagram და Facebook?' },
            a: { en: 'Instagram has to be a professional account (Business or Creator) and Facebook has to be a Page you manage. A personal profile cannot be connected. The setup guide shows every screen.', ka: 'Instagram უნდა იყოს პროფესიული ანგარიში (Business ან Creator), Facebook კი გვერდი (Page), რომელსაც მართავთ. პირადი პროფილი ვერ დაკავშირდება. გზამკვლევი ყველა ეკრანს გაჩვენებთ.' },
            steps: {
                en: ['Open {Connected accounts}.', 'Press {Connect} next to Instagram or Facebook.', 'Log in and allow all the permissions Meta asks for.', 'Choose your Page or account.'],
                ka: ['გახსენით {Connected accounts}.', 'დააჭირეთ {Connect} Instagram-ის ან Facebook-ის გვერდით.', 'შედით ანგარიშზე და დართეთ ყველა ნებართვა, რასაც Meta ითხოვს.', 'აირჩიეთ თქვენი გვერდი ან ანგარიში.'],
            },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'connect-fails',
            q: { en: 'Connecting fails, or my Page or account is not in the list.', ka: 'დაკავშირება ვერ ხერხდება, ან ჩემი გვერდი სიაში არ ჩანს.' },
            a: { en: 'This is almost always the account type or a permission that was left off.', ka: 'მიზეზი თითქმის ყოველთვის ანგარიშის ტიპი ან გამორთული ნებართვაა.' },
            steps: {
                en: ['In the Instagram app, check that the account is professional (Settings → Account type).', 'Check that you are an admin of the Facebook Page.', 'Log in with the Facebook profile that manages that Page.', 'Connect again and leave every permission switched on.', 'Still failing? Follow the setup guide, or write to us on {Help and ideas}.'],
                ka: ['Instagram აპში შეამოწმეთ, რომ ანგარიში პროფესიულია (Settings → Account type).', 'შეამოწმეთ, რომ Facebook გვერდის ადმინისტრატორი ხართ.', 'შედით იმ Facebook პროფილით, რომელიც ამ გვერდს მართავს.', 'დააკავშირეთ თავიდან და ყველა ნებართვა ჩართული დატოვეთ.', 'თუ მაინც ვერ ხერხდება, მიჰყევით გზამკვლევს ან მოგვწერეთ გვერდზე {Help and ideas}.'],
            },
            link: { route: 'guide', label: 'Setup guide' },
        },
        {
            id: 'reconnect',
            q: { en: 'An account says “Needs attention” or messages stopped arriving.', ka: 'ანგარიშს აწერია „საჭიროებს ყურადღებას“ ან შეტყობინებები აღარ მოდის.' },
            a: { en: 'The login to Meta expires or gets cancelled, for example after a password change. Logging in again fixes it; chats already here stay.', ka: 'Meta-ში შესვლის ნებართვას ვადა გასდის ან უქმდება, მაგალითად პაროლის შეცვლის შემდეგ. თავიდან შესვლა აგვარებს; არსებული ჩატები რჩება.' },
            steps: {
                en: ['Open {Connected accounts}.', 'On the account, press {Log in again} or {Connect again}.', 'Allow every permission.', 'Send a test message from another account and check {Chats}.'],
                ka: ['გახსენით {Connected accounts}.', 'ანგარიშთან დააჭირეთ {Log in again} ან {Connect again}.', 'დართეთ ყველა ნებართვა.', 'სხვა ანგარიშიდან გაგზავნეთ სატესტო შეტყობინება და შეამოწმეთ {Chats}.'],
            },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'whatsapp',
            q: { en: 'What do I need for WhatsApp?', ka: 'რა მჭირდება WhatsApp-ისთვის?' },
            a: { en: 'Either a new phone number that is not on WhatsApp, or the number you already use in the WhatsApp Business app. With the WhatsApp Business app you keep answering on your phone too: what you write there also appears here, and the AI leaves that chat to you. Open the app on the phone at least once every two weeks, or WhatsApp disconnects it. A number in normal WhatsApp has to move to the free WhatsApp Business app first. Old chats from the phone are not brought here.', ka: 'ან ახალი ნომერი, რომელიც WhatsApp-ზე არ არის, ან ის, რომელსაც უკვე WhatsApp Business აპში იყენებთ. WhatsApp Business-ით ტელეფონიდანაც აგრძელებთ პასუხს: იქ დაწერილი აქაც ჩანს და AI ამ ჩატს თქვენ გიტოვებთ. ტელეფონზე აპი ორ კვირაში ერთხელ მაინც გახსენით, თორემ WhatsApp კავშირს გათიშავს. ჩვეულებრივი WhatsApp-ის ნომერი ჯერ უფასო WhatsApp Business აპში უნდა გადაიტანოთ. ტელეფონის ძველი ჩატები აქ არ გადმოდის.' },
            steps: { en: ['Open {Connected accounts}.', 'Under WhatsApp, press {Connect} and choose your business.', 'Type the number. If it is in the WhatsApp Business app, scan the QR code with that app; a new number gets a code to confirm.'], ka: ['გახსენით {Connected accounts}.', 'WhatsApp-თან დააჭირეთ {Connect} და აირჩიეთ თქვენი ბიზნესი.', 'ჩაწერეთ ნომერი. თუ ის WhatsApp Business აპშია, QR კოდი ამ აპით დაასკანერეთ; ახალ ნომერზე დასადასტურებელი კოდი მოვა.'] },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'disconnect',
            q: { en: 'How do I disconnect an account?', ka: 'როგორ გავთიშო ანგარიში?' },
            a: { en: 'New messages stop coming from it. Chats already here stay.', ka: 'მისგან ახალი შეტყობინებები აღარ მოვა. უკვე არსებული ჩატები რჩება.' },
            steps: { en: ['Open {Connected accounts}.', 'Press {Disconnect} on the account and confirm.'], ka: ['გახსენით {Connected accounts}.', 'ანგარიშთან დააჭირეთ {Disconnect} და დაადასტურეთ.'] },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
    ],
};

export default section;
