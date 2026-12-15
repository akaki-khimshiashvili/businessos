import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'responder',
    title: { en: 'Your AI responder', ka: 'თქვენი AI პასუხების ასისტენტი' },
    summary: { en: 'How the AI answers, what it knows, connecting chats and taking over', ka: 'როგორ პასუხობს AI, რა იცის, ჩატების დაკავშირება და ჩატის აღება' },
    articles: [
        {
            id: 'how',
            q: { en: 'How does the AI answer my customers?', ka: 'როგორ პასუხობს AI ჩემს კლიენტებს?' },
            a: { en: 'It answers Instagram, Facebook and WhatsApp messages in seconds, day and night, using only what you wrote in the app: your services, prices and the things you want customers to know. It takes no orders and books nothing. If it does not know, it hands the chat to your team.', ka: 'ის პასუხობს Instagram-ის, Facebook-ისა და WhatsApp-ის შეტყობინებებს წამებში, დღე და ღამე, მხოლოდ იმის მიხედვით, რაც აპში ჩაწერეთ: თქვენი სერვისები, ფასები და ინფორმაცია, რაც კლიენტმა უნდა იცოდეს. ის შეკვეთებს არ იღებს და არაფერს არ წერს. თუ პასუხი არ იცის, ჩატს თქვენს გუნდს გადასცემს.' },
            steps: { en: ['Open {AI assistant}.', 'Switch {AI assistant answers buyers} on or off.'], ka: ['გახსენით {AI assistant}.', 'ჩართეთ ან გათიშეთ {AI assistant answers buyers}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'services',
            q: { en: 'How do I add my services and prices?', ka: 'როგორ დავამატო სერვისები და ფასები?' },
            a: { en: 'Each service has a name, an optional description and an optional price. The AI tells customers exactly this, so keep it up to date. Switch a service off to stop the AI from mentioning it.', ka: 'თითოეულ სერვისს აქვს სახელი, სურვილისამებრ აღწერა და ფასი. AI კლიენტებს ზუსტად ამას ეუბნება, ამიტომ განაახლეთ. სერვისის გამორთვისას AI მას აღარ ახსენებს.' },
            steps: { en: ['Open {Services} and press {Add service}.', 'Write the name, the price and a short description.'], ka: ['გახსენით {Services} და დააჭირეთ {Add service}.', 'ჩაწერეთ სახელი, ფასი და მოკლე აღწერა.'] },
            link: { route: 'services.index', label: 'Services' },
        },
        {
            id: 'knowledge',
            q: { en: 'How do I teach the AI about my business?', ka: 'როგორ ვასწავლო AI-ს ჩემი ბიზნესის შესახებ?' },
            a: { en: 'Write down in your own words whatever you answer again and again: opening hours, how to find you, how to get started, payment, cancellation. Each note can be switched off without deleting it.', ka: 'საკუთარი სიტყვებით ჩაწერეთ ყველაფერი, რასაც სულ იმეორებთ: სამუშაო საათები, როგორ მოგვაგენით, როგორ დავიწყოთ, გადახდა, გაუქმება. ყოველი ჩანაწერის გამორთვა წაშლის გარეშეც შეიძლება.' },
            steps: { en: ['Open {What the AI knows}.', 'Pick a suggested topic or press {Add}.', 'Write the answer and save it.'], ka: ['გახსენით {What the AI knows}.', 'აირჩიეთ შემოთავაზებული თემა ან დააჭირეთ {Add}.', 'ჩაწერეთ პასუხი და შეინახეთ.'] },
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
            a: { en: 'Yes. After you connect an account, the AI reads its public profile, your recent posts and your website, and drafts your services, prices and answers. You check and edit the draft: nothing is saved until you press Save. The AI can be wrong, so check prices and opening hours.', ka: 'დიახ. ანგარიშის დაკავშირების შემდეგ AI კითხულობს მის საჯარო პროფილს, ბოლო პოსტებს და თქვენს ვებსაიტს და ამზადებს სერვისების, ფასებისა და პასუხების დრაფტს. თქვენ ამოწმებთ და ასწორებთ: შენახვამდე არაფერი ინახება. AI-ს შეიძლება შეეშალოს, ამიტომ გადაამოწმეთ ფასები და სამუშაო საათები.' },
            steps: { en: ['Open {Connected accounts} and connect Instagram or Facebook.', 'Open the draft when it is ready and check every item.', 'Untick or fix what is wrong, then save.'], ka: ['გახსენით {Connected accounts} და დააკავშირეთ Instagram ან Facebook.', 'დრაფტის მზადყოფნისას გახსენით და შეამოწმეთ ყველა პუნქტი.', 'მოხსენით ნიშანი ან შეასწორეთ არასწორი, შემდეგ შეინახეთ.'] },
            link: { route: 'profile-import.show', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'posts',
            q: { en: 'How do I publish a post and see how it did?', ka: 'როგორ გამოვაქვეყნო პოსტი და ვნახო, როგორ გამოვიდა?' },
            a: { en: 'Write a caption, add photos and pick Instagram, Facebook or both: publish at once or at a time you choose. Open any post in the list to see its numbers (reach, likes, comments), read the comments, edit the text or remove it.', ka: 'დაწერეთ ტექსტი, დაამატეთ ფოტოები და აირჩიეთ Instagram, Facebook ან ორივე: გამოაქვეყნეთ მაშინვე ან თქვენთვის სასურველ დროს. სიაში ნებისმიერი პოსტის გახსნით ნახავთ მის მაჩვენებლებს (ნახვები, მოწონებები, კომენტარები), წაიკითხავთ კომენტარებს, შეცვლით ტექსტს ან წაშლით მას.' },
            steps: { en: ['Open {Posts} and press {New post}.', 'Add photos, write the caption and pick where to post.', 'Press {Publish now} or choose a time.'], ka: ['გახსენით {Posts} და დააჭირეთ {New post}.', 'დაამატეთ ფოტოები, დაწერეთ ტექსტი და აირჩიეთ სად გამოქვეყნდეს.', 'დააჭირეთ {Publish now} ან აირჩიეთ დრო.'] },
            link: { route: 'posts.index', label: 'Posts' },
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
