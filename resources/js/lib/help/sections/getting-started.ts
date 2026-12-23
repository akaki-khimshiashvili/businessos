import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'getting-started',
    title: { en: 'Getting started', ka: 'დაწყება' },
    summary: { en: 'First steps, language, phone and computer', ka: 'პირველი ნაბიჯები, ენა, ტელეფონი და კომპიუტერი' },
    articles: [
        {
            id: 'first-setup',
            q: { en: 'I just signed up. What do I do first?', ka: 'ახლახან დავრეგისტრირდი. საიდან დავიწყო?' },
            a: { en: 'Follow the checklist. It takes you through everything your business needs, in order, and says what to do at each step.', ka: 'მიჰყევით ნაბიჯების სიას. ის თანმიმდევრობით გაგატარებთ ყველაფერში, რაც თქვენს ბიზნესს სჭირდება, და ყოველ ნაბიჯზე გეტყვით, რა გააკეთოთ.' },
            steps: {
                en: ['Fill in your phone and city in {Shop details}.', 'Add your products, one by one or from Excel.', 'Set delivery prices and how buyers can pay.', 'Connect Instagram and Facebook.', 'Turn on the AI assistant, if your plan has AI replies.', 'Publish your website.'],
                ka: ['შეავსეთ ტელეფონი და ქალაქი გვერდზე {Shop details}.', 'დაამატეთ პროდუქტები სათითაოდ ან Excel-იდან.', 'მიუთითეთ მიწოდების ფასები და გადახდის გზები.', 'დააკავშირეთ Instagram და Facebook.', 'ჩართეთ AI ასისტენტი, თუ თქვენს გეგმას აქვს AI პასუხები.', 'გამოაქვეყნეთ ვებსაიტი.'],
            },
        },
        {
            id: 'home-page',
            q: { en: 'What does the Home page show?', ka: 'რას აჩვენებს მთავარი გვერდი?' },
            a: { en: 'It is the first page a shop owner sees after signing in: new orders and chats waiting for you, today’s orders, sales and messages, this month’s money, the latest orders and stock that is running out. Staff start on their orders or chats instead.', ka: 'ეს პირველი გვერდია, რომელსაც მაღაზიის მფლობელი შესვლის შემდეგ ხედავს: ახალი შეკვეთები და მომლოდინე ჩატები, დღევანდელი შეკვეთები, გაყიდვები და შეტყობინებები, ამ თვის ფინანსები, ბოლო შეკვეთები და ამოწურვადი მარაგი. თანამშრომლები პირდაპირ შეკვეთებზე ან ჩატებზე ხვდებიან.' },
            steps: { en: ['Open {Home}.', 'Press a number to open what it counts.'], ka: ['გახსენით {Home}.', 'დააჭირეთ რიცხვს, რომ შესაბამისი სია გაიხსნას.'] },
            link: { route: 'home', label: 'Home', can: 'manageShop' },
        },
        {
            id: 'checklist-gone',
            q: { en: 'The setup checklist disappeared. How do I open it again?', ka: 'ნაბიჯების სია გაქრა. როგორ გავხსნა თავიდან?' },
            a: { en: 'It can be opened again at any time. Only someone who manages the shop sees it.', ka: 'ნებისმიერ დროს შეგიძლიათ თავიდან გახსნათ. მას მხოლოდ მაღაზიის მმართველი ხედავს.' },
            steps: { en: ['Open {More}.', 'Tap {First steps}.'], ka: ['გახსენით {More}.', 'აირჩიეთ {First steps}.'] },
            link: { route: 'more', label: 'More', can: 'manageShop' },
        },
        {
            id: 'language',
            q: { en: 'How do I switch between Georgian and English, or dark mode?', ka: 'როგორ შევცვალო ენა (ქართული/ინგლისური) ან ჩავრთო მუქი რეჟიმი?' },
            a: { en: 'Both are on the More page and are remembered on this device.', ka: 'ორივე პარამეტრი გვერდზე „მეტი“ არის და ამ მოწყობილობაზე ინახება.' },
            steps: {
                en: ['Open {More}.', 'Find {Preferences}.', 'Choose the {Language}, and under {Appearance} pick {Auto}, {Light} or {Dark}.'],
                ka: ['გახსენით {More}.', 'იპოვეთ {Preferences}.', 'აირჩიეთ {Language}, ხოლო {Appearance}-ში: {Auto}, {Light} ან {Dark}.'],
            },
            link: { route: 'more', label: 'More' },
        },
        {
            id: 'phone',
            q: { en: 'Can I use BusinessOS on my phone?', ka: 'შემიძლია BusinessOS ტელეფონიდან გამოვიყენო?' },
            a: { en: 'Yes. It works in the phone’s browser, and you can put it on your home screen so it opens like an app. Sections that do not fit in the bottom bar are under More.', ka: 'დიახ. მუშაობს ტელეფონის ბრაუზერში და შეგიძლიათ მთავარ ეკრანზე დაამატოთ, რომ აპლიკაციასავით გაიხსნას. განყოფილებები, რომლებიც ქვედა ზოლში არ ეტევა, „მეტშია“.' },
            steps: {
                en: ['iPhone: open BusinessOS in Safari, tap Share, then “Add to Home Screen”.', 'Android: open it in Chrome, tap the ⋮ menu, then “Add to Home screen”.'],
                ka: ['iPhone: გახსენით BusinessOS Safari-ში, დააჭირეთ Share-ს, შემდეგ „Add to Home Screen“.', 'Android: გახსენით Chrome-ში, დააჭირეთ ⋮ მენიუს, შემდეგ „Add to Home screen“.'],
            },
        },
        {
            id: 'sounds',
            q: { en: 'I do not hear anything or get pop-ups when a message arrives.', ka: 'ახალი შეტყობინებისას ხმა არ მესმის და შეტყობინება არ ამომდის.' },
            a: { en: 'Sounds and desktop pop-ups are set per device, and the browser has to allow them. You are alerted when a chat needs you, not for chats the assistant is answering or for each further message. Keep BusinessOS open in a browser tab; the tab can be in the background.', ka: 'ხმა და ამომხტარი შეტყობინებები თითოეულ მოწყობილობაზე ცალკე ირთვება და ბრაუზერმა უნდა დართოს ნება. სიგნალს მიიღებთ, როცა ჩატს თქვენ სჭირდებით, და არა იმ ჩატებზე, რომლებსაც ასისტენტი პასუხობს, ან ყოველ მომდევნო შეტყობინებაზე. BusinessOS ბრაუზერის ჩანართში გახსნილი უნდა იყოს; ჩანართი შეიძლება ფონზე იყოს.' },
            steps: {
                en: ['Open the bell (notifications).', 'In {Sounds and alerts}, turn on {Play sounds} and raise the {Volume}.', 'Turn on {Desktop notifications} and choose Allow when the browser asks.', 'If the browser already blocked them, allow notifications for this site in the browser’s site settings (the icon next to the address).', 'Use {Check it works} to test.'],
                ka: ['გახსენით ზარის ხატულა (შეტყობინებები).', 'განყოფილებაში {Sounds and alerts} ჩართეთ {Play sounds} და აუწიეთ: {Volume}.', 'ჩართეთ {Desktop notifications} და ბრაუზერის კითხვაზე აირჩიეთ Allow (ნებართვა).', 'თუ ბრაუზერმა უკვე დაბლოკა, მისამართის გვერდით ხატულიდან საიტის პარამეტრებში დართეთ შეტყობინებების ნება.', 'შესამოწმებლად გამოიყენეთ {Check it works}.'],
            },
        },
        {
            id: 'morning-summary',
            q: { en: 'What is the morning summary and how do I change it or turn it off?', ka: 'რა არის დილის შეჯამება და როგორ შევცვალო ან გავთიშო?' },
            a: { en: 'It is your day at a glance: orders to confirm and send, waiting chats, low and sold-out items and payments due. You see it on the Shop details page any time, and in the app’s notifications at the hour you pick (9:00 unless you change it). It is not emailed.', ka: 'ის მოკლედ გაჩვენებთ დღეს: დასადასტურებელ და გასაგზავნ შეკვეთებს, მომლოდინე ჩატებს, ამოწურვად და გაყიდულ ნივთებს და გადასახდელებს. ნახავთ ნებისმიერ დროს მაღაზიის მონაცემების გვერდზე, ხოლო არჩეულ საათზე (თავიდან 9:00) აპის შეტყობინებებშიც მოვა. ელფოსტაზე არ იგზავნება.' },
            steps: { en: ['Open {Shop details}.', 'In {Summary and data}, switch {Show me the morning summary} on or off, pick the time and {What to show}.', 'Press {Save}.'], ka: ['გახსენით {Shop details}.', 'განყოფილებაში {Summary and data} ჩართეთ ან გათიშეთ {Show me the morning summary}, აირჩიეთ დრო და {What to show}.', 'დააჭირეთ {Save}.'] },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
        {
            id: 'shop-details',
            q: { en: 'How do I change the shop name, phone, currency or time zone?', ka: 'როგორ შევცვალო მაღაზიის სახელი, ტელეფონი, ვალუტა ან დროის სარტყელი?' },
            a: { en: 'All are in Shop details. Changing the currency does not convert prices: every saved amount keeps its number and only the sign changes, so check your prices afterwards. A new shop name also changes the website address, if the new one is free.', ka: 'ყველაფერი გვერდზე „მაღაზიის მონაცემებია“. ვალუტის შეცვლა ფასებს არ გადაიანგარიშებს: რიცხვი იგივე რჩება, იცვლება მხოლოდ ნიშანი, ამიტომ შემდეგ გადაამოწმეთ ფასები. სახელის შეცვლისას საიტის მისამართიც იცვლება, თუ ახალი თავისუფალია.' },
            steps: { en: ['Open {Shop details}.', 'Change {Shop name}, {Shop phone}, {City}, {Country}, {Currency} or {Time zone}.', 'Press {Save}.'], ka: ['გახსენით {Shop details}.', 'შეცვალეთ {Shop name}, {Shop phone}, {City}, {Country}, {Currency} ან {Time zone}.', 'დააჭირეთ {Save}.'] },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
        {
            id: 'delivery-setup',
            q: { en: 'How do I set delivery prices, payment options and return rules?', ka: 'როგორ მივუთითო მიწოდების ფასები, გადახდის გზები და დაბრუნების წესები?' },
            a: { en: 'These are used on new orders, shown on your website, and the AI assistant answers buyers from them.', ka: 'ისინი ახალ შეკვეთებში ივსება, საიტზე ჩანს და AI ასისტენტი მათ მიხედვით პასუხობს მყიდველებს.' },
            steps: {
                en: ['Open {Shop details}.', 'In {Delivery}, set the {Usual delivery price} and, if they differ, {Prices by city or district}.', 'Under {How buyers can pay}, choose the options and add {Bank details for buyers}.', 'In {Returns and trust}, write your {Return conditions}.', 'Add {Common questions} with your answers.', 'Press {Save}.'],
                ka: ['გახსენით {Shop details}.', 'განყოფილებაში {Delivery} მიუთითეთ {Usual delivery price} და, თუ განსხვავდება, {Prices by city or district}.', 'განყოფილებაში {How buyers can pay} აირჩიეთ ვარიანტები და დაამატეთ {Bank details for buyers}.', 'განყოფილებაში {Returns and trust} ჩაწერეთ {Return conditions}.', 'დაამატეთ {Common questions} თქვენი პასუხებით.', 'დააჭირეთ {Save}.'],
            },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
        {
            id: 'assistant-knowledge',
            q: { en: 'The assistant keeps passing chats to us. What should I tell it?', ka: 'ასისტენტი ხშირად გადმოგვცემს ჩატებს. რა ვუთხრა?' },
            a: { en: 'It hands a chat over when it lacks a fact. Write the facts once in Shop details: opening hours, delivery times, warranty, sizes, gift wrapping and so on. Questions it could not answer are listed there too, waiting for your answer.', ka: 'ის ჩატს მაშინ გადმოგცემთ, როცა ინფორმაცია აკლია. ერთხელ ჩაწერეთ გვერდზე „მაღაზიის მონაცემები“: სამუშაო საათები, მიწოდების ვადები, გარანტია, ზომები, სასაჩუქრე შეფუთვა და სხვა. იქვე ჩანს კითხვები, რომლებზეც ვერ უპასუხა და თქვენს პასუხს ელოდება.' },
            steps: {
                en: ['Open {Shop details}.', 'In {AI assistant}, tap an empty topic and fill it in.', 'Press {Save}.', 'In {Common questions}, under {Questions the assistant could not answer}, write an answer and press {Save answer}.'],
                ka: ['გახსენით {Shop details}.', 'განყოფილებაში {AI assistant} დააჭირეთ ცარიელ თემას და შეავსეთ.', 'დააჭირეთ {Save}.', 'განყოფილებაში {Common questions}, ბლოკში {Questions the assistant could not answer}, ჩაწერეთ პასუხი და დააჭირეთ {Save answer}.'],
            },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
    ],
};

export default section;
