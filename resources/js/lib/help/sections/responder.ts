import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'responder',
    title: { en: 'Your AI responder', ka: 'თქვენი AI პასუხების ასისტენტი' },
    summary: { en: 'How the AI answers, what it knows, connecting chats and taking over', ka: 'როგორ პასუხობს AI, რა იცის, ჩატების დაკავშირება და ჩატის აღება' },
    articles: [
        {
            id: 'how',
            q: { en: 'How does the AI answer my customers?', ka: 'როგორ პასუხობს AI ჩემს კლიენტებს?' },
            a: { en: 'It answers Instagram, Facebook and WhatsApp messages in seconds, day and night, using only what you wrote on the What the AI knows page: your services, prices and the things you want customers to know. It takes no orders and books nothing. If it does not know, it hands the chat to your team.', ka: 'ის პასუხობს Instagram-ის, Facebook-ისა და WhatsApp-ის შეტყობინებებს წამებში, დღე და ღამე, მხოლოდ იმის მიხედვით, რაც გვერდზე „რა იცის AI-მ“ ჩაწერეთ: თქვენი სერვისები, ფასები და ინფორმაცია, რაც კლიენტმა უნდა იცოდეს. ის შეკვეთებს არ იღებს და არაფერს არ წერს. თუ პასუხი არ იცის, ჩატს თქვენს გუნდს გადასცემს.' },
            steps: { en: ['Open {AI assistant}.', 'Switch {AI assistant answers buyers} on or off.'], ka: ['გახსენით {AI assistant}.', 'ჩართეთ ან გათიშეთ {AI assistant answers buyers}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'services',
            q: { en: 'How do I add my services and prices?', ka: 'როგორ დავამატო სერვისები და ფასები?' },
            a: { en: 'Write them on {What the AI knows}, like everything else your AI should know. Add one entry per service: the name as the title, and in the text what it is, the price with its currency, how long it takes and how to get it. If several things are parts of one product, write them as one entry. Switch an entry off to stop the AI from mentioning it.', ka: 'ჩაწერეთ გვერდზე {What the AI knows}, როგორც ყველაფერი სხვა, რაც AI-მ უნდა იცოდეს. თითო სერვისზე თითო ჩანაწერი დაამატეთ: სათაურში სახელი, ტექსტში კი რა არის, რა ღირს და რა ვალუტაში, რამდენ ხანს გრძელდება და როგორ მიიღოს. თუ რამდენიმე რამ ერთი პროდუქტის ნაწილია, ჩაწერეთ ერთ ჩანაწერად. ჩანაწერის გამორთვისას AI მას აღარ ახსენებს.' },
            steps: { en: ['Open {What the AI knows} and press {Add}.', 'Write the name of the service as the title, and the price and details in the text.', 'Press {Save}.'], ka: ['გახსენით {What the AI knows} და დააჭირეთ {Add}.', 'სათაურში ჩაწერეთ სერვისის სახელი, ტექსტში კი ფასი და დეტალები.', 'დააჭირეთ {Save}.'] },
            link: { route: 'knowledge.index', label: 'What the AI knows' },
        },
        {
            id: 'knowledge',
            q: { en: 'How do I teach the AI about my business?', ka: 'როგორ ვასწავლო AI-ს ჩემი ბიზნესის შესახებ?' },
            a: { en: 'Write down in your own words whatever you answer again and again: opening hours, how to find you, how to get started, payment, cancellation. Each note can be switched off without deleting it.', ka: 'საკუთარი სიტყვებით ჩაწერეთ ყველაფერი, რასაც სულ იმეორებთ: სამუშაო საათები, როგორ მოგვაგენით, როგორ დავიწყოთ, გადახდა, გაუქმება. ყოველი ჩანაწერის გამორთვა წაშლის გარეშეც შეიძლება.' },
            steps: { en: ['Open {What the AI knows}.', 'Pick a suggested topic or press {Add}.', 'Write the answer and save it.'], ka: ['გახსენით {What the AI knows}.', 'აირჩიეთ შემოთავაზებული თემა ან დააჭირეთ {Add}.', 'ჩაწერეთ პასუხი და შეინახეთ.'] },
            link: { route: 'knowledge.index', label: 'What the AI knows' },
        },
        {
            id: 'staff',
            q: { en: 'How do I tell the AI about my staff, and who a customer should contact?', ka: 'როგორ ვუთხრა AI-ს ჩემი თანამშრომლების შესახებ და ვის მიმართოს კლიენტმა?' },
            a: { en: 'Write it as a note on {What the AI knows}: who does what, and whom a customer should contact for which question, with the phone number. For example: "For repairs contact Nino, 599 12 34 56. For payments contact Giorgi, 577 65 43 21." The AI gives customers these names and numbers, so write only what they may see. {Team} is something else: that is who can sign in to this app, and the AI does not read it.', ka: 'ჩაწერეთ ეს გვერდზე {What the AI knows}: ვინ რას აკეთებს და რომელ საკითხზე ვის მიმართოს კლიენტმა, ტელეფონის ნომრით. მაგალითად: „შეკეთებაზე დაუკავშირდით ნინოს, 599 12 34 56. გადახდის საკითხზე დაუკავშირდით გიორგის, 577 65 43 21.“ AI ამ სახელებსა და ნომრებს კლიენტებს ეუბნება, ამიტომ ჩაწერეთ მხოლოდ ის, რისი ნახვაც მათ შეუძლიათ. {Team} სხვა რამეა: იქ წერია, ვინ შედის ამ აპში, და AI მას არ კითხულობს.' },
            steps: { en: ['Open {What the AI knows} and press {Add}.', 'Write the names, what each person is for and their phone numbers.', 'Press {Save}.'], ka: ['გახსენით {What the AI knows} და დააჭირეთ {Add}.', 'ჩაწერეთ სახელები, ვინ რა საკითხზეა და მათი ნომრები.', 'დააჭირეთ {Save}.'] },
            link: { route: 'knowledge.index', label: 'What the AI knows' },
        },
        {
            id: 'connect',
            q: { en: 'How do I connect Instagram, Facebook or WhatsApp?', ka: 'როგორ დავაკავშირო Instagram, Facebook ან WhatsApp?' },
            a: { en: 'Connect the account once and its messages arrive here by themselves. Until an account is connected, the AI has nothing to answer.', ka: 'ანგარიში ერთხელ დააკავშირეთ და მისი შეტყობინებები აქ თავისით მოვა. სანამ ანგარიში დაკავშირებული არ არის, AI-ს პასუხი არაფერზე აქვს.' },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'import-profile',
            q: { en: 'Can the AI fill in my business details from Instagram or Facebook?', ka: 'შეუძლია AI-ს ჩემი ბიზნესის დეტალების შევსება Instagram-ის ან Facebook-ის მიხედვით?' },
            a: { en: 'Yes. Connect an account or write your website address on {Business details}, then press the button there. Nothing is read until you press it. The AI reads your public profile, recent posts and website and drafts what it should know, services and prices included. You check the draft: nothing is saved until you press Save. You can do this 4 times a month. The AI can be wrong, so check prices and opening hours.', ka: 'დიახ. გვერდზე {Business details} დააკავშირეთ ანგარიში ან ჩაწერეთ ვებსაიტის მისამართი და იქვე დააჭირეთ ღილაკს. სანამ არ დააჭერთ, არაფერი იკითხება. AI კითხულობს თქვენს საჯარო პროფილს, ბოლო პოსტებს და ვებსაიტს და ამზადებს ინფორმაციას, რაც AI-მ უნდა იცოდეს, სერვისებისა და ფასების ჩათვლით. თქვენ ამოწმებთ: შენახვამდე არაფერი ინახება. ამის გაკეთება თვეში 4-ჯერ შეიძლება. AI-ს შეიძლება შეეშალოს, ამიტომ გადაამოწმეთ ფასები და სამუშაო საათები.' },
            steps: { en: ['Open {Business details}.', 'Connect Instagram or Facebook, or write your website address.', 'Press {Fill in from my accounts} or {Read my website}.', 'When it is ready, press {Check and save}.'], ka: ['გახსენით {Business details}.', 'დააკავშირეთ Instagram ან Facebook, ან ჩაწერეთ ვებსაიტის მისამართი.', 'დააჭირეთ {Fill in from my accounts} ან {Read my website}.', 'როცა მზად იქნება, დააჭირეთ {Check and save}.'] },
            link: { route: 'settings.shop', label: 'Business details', can: 'manageShop' },
        },
        {
            id: 'posts',
            q: { en: 'How do I publish a post and see how it did?', ka: 'როგორ გამოვაქვეყნო პოსტი და ვნახო, როგორ გამოვიდა?' },
            a: { en: 'Write a caption, add photos and pick Instagram, Facebook or both: publish at once or at a time you choose. Open any post in the list to see its numbers (reach, likes, comments), read the comments, edit the text or remove it.', ka: 'დაწერეთ ტექსტი, დაამატეთ ფოტოები და აირჩიეთ Instagram, Facebook ან ორივე: გამოაქვეყნეთ მაშინვე ან თქვენთვის სასურველ დროს. სიაში ნებისმიერი პოსტის გახსნით ნახავთ მის მაჩვენებლებს (ნახვები, მოწონებები, კომენტარები), წაიკითხავთ კომენტარებს, შეცვლით ტექსტს ან წაშლით მას.' },
            steps: { en: ['Open {Posts} and press {New post}.', 'Add photos, write the caption and pick where to post.', 'Press {Publish now} or choose a time.'], ka: ['გახსენით {Posts} და დააჭირეთ {New post}.', 'დაამატეთ ფოტოები, დაწერეთ ტექსტი და აირჩიეთ სად გამოქვეყნდეს.', 'დააჭირეთ {Publish now} ან აირჩიეთ დრო.'] },
            link: { route: 'posts.index', label: 'Posts' },
        },
        {
            id: 'leads',
            q: { en: 'How do I see who is ready to book or buy?', ka: 'როგორ ვნახო, ვინ არის მზად ჩასაწერად ან საყიდლად?' },
            a: { en: 'Everyone who writes is saved under {Customers}. The AI reads each chat and marks the person {Hot} (ready to book, buy or call) or {Warm} (asking about prices or a service), with a few words on what they want. A phone number in a message also makes them {Hot}. You can change the mark in the chat, and your choice stays. {Write to them} lists hot leads you have not heard from for a day.', ka: 'ყველა, ვინც მოგწერთ, ინახება გვერდზე {Customers}. AI კითხულობს ჩატს და ადამიანს ნიშნავს: {Hot} (მზად არის ჩასაწერად, საყიდლად ან დასარეკად) ან {Warm} (ფასს ან სერვისს კითხულობს), და მოკლედ წერს, რა უნდა. შეტყობინებაში ტელეფონის ნომერიც ნიშნავს, რომ {Hot} არის. ნიშანს ჩატში შეცვლით და თქვენი არჩევანი დარჩება. {Write to them} აჩვენებს ცხელ ლიდებს, ვისგანაც ერთი დღეა არაფერი ისმის.' },
            steps: { en: ['Open {Customers} and choose {Hot}.', 'Open the person or their chat.', 'When they book or buy, press {Became a client}.'], ka: ['გახსენით {Customers} და აირჩიეთ {Hot}.', 'გახსენით ადამიანი ან მისი ჩატი.', 'როცა ჩაეწერება ან იყიდის, დააჭირეთ {Became a client}.'] },
            link: { route: 'customers.index', label: 'Customers', can: 'customers' },
        },
        {
            id: 'takeover',
            q: { en: 'How do I take over a chat?', ka: 'როგორ ავიღო ჩატი ჩემზე?' },
            a: { en: 'Open the chat and press {Take over}: the AI stops and you write yourself. When you are done, press {Finished} or {Let AI answer} to give the chat back.', ka: 'გახსენით ჩატი და დააჭირეთ {Take over}: AI ჩერდება და თავად წერთ. დასრულების შემდეგ დააჭირეთ {Finished} ან {Let AI answer}, რომ ჩატი დაუბრუნოთ.' },
            link: { route: 'inbox.index', label: 'Chats', can: 'chats' },
        },
    ],
};

export default section;
