import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'website',
    title: { en: 'Your website', ka: 'თქვენი ვებსაიტი' },
    summary: { en: 'Design, publishing, address, taking it offline', ka: 'დიზაინი, გამოქვეყნება, მისამართი, გათიშვა' },
    articles: [
        {
            id: 'publish',
            q: { en: 'How do I make my website and publish it?', ka: 'როგორ გავაკეთო საიტი და გამოვაქვეყნო?' },
            a: { en: 'Your products appear on it by themselves. You pick the look. Only the owner can change the website.', ka: 'პროდუქტები საიტზე თავისით ჩნდება. თქვენ ირჩევთ იერსახეს. საიტის შეცვლა მხოლოდ მფლობელს შეუძლია.' },
            steps: { en: ['Open {Marketing}, then {Website}.', 'Press {Edit the website} and go through the steps.', 'Check {Preview} on {Phone} and {Computer}.', 'Press {Publish website}. It takes a few seconds.', 'Press {Copy link} and share it.'], ka: ['გახსენით {Marketing}, შემდეგ {Website}.', 'დააჭირეთ {Edit the website} და გაიარეთ საფეხურები.', 'ნახეთ {Preview}: {Phone} და {Computer}.', 'დააჭირეთ {Publish website}. რამდენიმე წამი სჭირდება.', 'დააჭირეთ {Copy link} და გააზიარეთ.'] },
            link: { route: 'website.index', label: 'Website', can: 'manageShop' },
        },
        {
            id: 'not-updated',
            q: { en: 'I changed something but the website still shows the old version.', ka: 'რაღაც შევცვალე, საიტი კი ძველს აჩვენებს.' },
            a: { en: 'Design changes stay a draft until you publish. Price and stock changes on a live site show within about a minute.', ka: 'დიზაინის ცვლილება გამოქვეყნებამდე მონახაზად რჩება. გამოქვეყნებულ საიტზე ფასი და მარაგი დაახლოებით ერთ წუთში ახლდება.' },
            steps: { en: ['Open {Website}.', 'Press {Publish again} (or {Save and publish} in the editor).', 'Wait a minute and reload the site.'], ka: ['გახსენით {Website}.', 'დააჭირეთ {Publish again} (ან რედაქტორში {Save and publish}).', 'დაელოდეთ ერთ წუთს და საიტი განაახლეთ.'] },
            link: { route: 'website.index', label: 'Website', can: 'manageShop' },
        },
        {
            id: 'publish-failed',
            q: { en: 'Publishing failed.', ka: 'გამოქვეყნება ვერ მოხერხდა.' },
            a: { en: 'It is usually a short outage on the hosting side. Your changes are kept.', ka: 'ჩვეულებრივ ეს ჰოსტინგის დროებითი ხარვეზია. ცვლილებები შენახულია.' },
            steps: { en: ['Wait a few minutes.', 'Press {Publish website} again.', 'If it still fails, write to us on {Help and ideas}.'], ka: ['დაელოდეთ რამდენიმე წუთს.', 'ხელახლა დააჭირეთ {Publish website}.', 'თუ ისევ ვერ ხერხდება, მოგვწერეთ გვერდზე {Help and ideas}.'] },
            link: { route: 'support.index', label: 'Help and ideas' },
        },
        {
            id: 'address',
            q: { en: 'How do I choose or change the website address?', ka: 'როგორ ავირჩიო ან შევცვალო საიტის მისამართი?' },
            a: { en: '3 to 40 characters: Latin letters, numbers and dashes. Changing it breaks the old link, including links already shared in chats and posts.', ka: '3-დან 40 სიმბოლომდე: ლათინური ასოები, ციფრები და ტირე. შეცვლისას ძველი ბმული აღარ იმუშავებს, მათ შორის ჩატებსა და პოსტებში გაზიარებული.' },
            steps: { en: ['Open {Website}, then {Website address}.', 'Type the name; taken names are refused.', 'Press {Save address}, then check the site and publish.'], ka: ['გახსენით {Website}, შემდეგ {Website address}.', 'ჩაწერეთ სახელი; დაკავებული არ მიიღება.', 'დააჭირეთ {Save address}, შემდეგ გადაამოწმეთ საიტი და გამოაქვეყნეთ.'] },
            link: { route: 'website.index', label: 'Website', can: 'manageShop' },
        },
        {
            id: 'offline',
            q: { en: 'How do I take the website offline?', ka: 'როგორ გავთიშო საიტი?' },
            a: { en: 'Your design is kept and you can publish again any time.', ka: 'დიზაინი ინახება და ნებისმიერ დროს შეგიძლიათ ხელახლა გამოაქვეყნოთ.' },
            steps: { en: ['Open {Website}.', 'Press {Take offline}.'], ka: ['გახსენით {Website}.', 'დააჭირეთ {Take offline}.'] },
            link: { route: 'website.index', label: 'Website', can: 'manageShop' },
        },
        {
            id: 'locked',
            q: { en: 'The website page says my website is my Shopify store.', ka: 'ვებსაიტის გვერდი წერს, რომ ჩემი საიტი Shopify მაღაზიაა.' },
            a: { en: 'While Shopify is connected, the website builder is locked. Disconnect Shopify to use it again.', ka: 'სანამ Shopify დაკავშირებულია, საიტის კონსტრუქტორი ჩაკეტილია. მის გამოსაყენებლად გათიშეთ Shopify.' },
            steps: { en: ['Open {Connected accounts}.', 'Disconnect the {Shopify store}. Imported products stay in your catalog.'], ka: ['გახსენით {Connected accounts}.', 'გათიშეთ {Shopify store}. შემოტანილი პროდუქტები კატალოგში რჩება.'] },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'sold-out-items',
            q: { en: 'Should sold-out items show on the website?', ka: 'საიტზე გაყიდული ნივთები უნდა ჩანდეს?' },
            a: { en: 'It is your choice. Shown ones are marked sold out and buyers can ask when they return.', ka: 'თქვენი არჩევანია. ნაჩვენებს „გაყიდულია“ აწერია და მყიდველს შეუძლია იკითხოს, როდის იქნება.' },
            steps: { en: ['Open {Website} and {Edit the website}.', 'Switch {Show sold-out items} on or off.', 'Save and publish.'], ka: ['გახსენით {Website} და {Edit the website}.', 'ჩართეთ ან გათიშეთ {Show sold-out items}.', 'შეინახეთ და გამოაქვეყნეთ.'] },
            link: { route: 'website.index', label: 'Website', can: 'manageShop' },
        },
    ],
};

export default section;
