import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'plan',
    title: { en: 'Plan and payments', ka: 'გეგმა და გადახდა' },
    summary: { en: 'Trial, AI chats, paying, cancelling', ka: 'საცდელი პერიოდი, AI ჩატები, გადახდა, გაუქმება' },
    articles: [
        {
            id: 'trial',
            q: { en: 'How does the free trial work?', ka: 'როგორ მუშაობს უფასო საცდელი პერიოდი?' },
            shopOnly: true,
            a: { en: '14 days with 200 AI chats in all. When either runs out, only the AI pauses; orders, chats and everything else keep working. One trial per phone number.', ka: '14 დღე და სულ 200 AI ჩატი. როცა რომელიმე ამოიწურება, ჩერდება მხოლოდ AI; შეკვეთები, ჩატები და დანარჩენი მუშაობს. ერთ ტელეფონის ნომერზე ერთი საცდელი პერიოდი.' },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'ai-chat',
            q: { en: 'What counts as one AI chat?', ka: 'რა ითვლება ერთ AI ჩატად?' },
            a: { en: 'A conversation with one buyer, counted from the assistant’s 3rd reply. A “hi” or “thanks” with one or two replies costs nothing. After 12 hours of silence a new conversation starts.', ka: 'საუბარი ერთ მყიდველთან, რომელიც ასისტენტის მე-3 პასუხიდან ითვლება. „გამარჯობა“ ან „მადლობა“ ერთი-ორი პასუხით არაფერს ხარჯავს. 12 საათის სიჩუმის შემდეგ ახალი საუბარი იწყება.' },
        },
        {
            id: 'used-up',
            q: { en: 'My AI chats ran out. What now?', ka: 'AI ჩატები ამომეწურა. რა ვქნა?' },
            a: { en: 'You can add 100 extra chats (they never expire and are used after the plan’s monthly ones), or move to a bigger plan. Meanwhile your team answers.', ka: 'შეგიძლიათ დაამატოთ 100 ჩატი (ვადა არ გასდის და გეგმის თვიური ჩატების შემდეგ იხარჯება) ან გადახვიდეთ უფრო დიდ გეგმაზე. მანამდე გუნდი პასუხობს.' },
            steps: { en: ['Open {AI assistant}.', 'Under {Limits}, add extra chats, or open {Plan} for a bigger plan.'], ka: ['გახსენით {AI assistant}.', 'განყოფილებაში {Limits} დაამატეთ ჩატები, ან უფრო დიდი პაკეტისთვის გახსენით {Plan}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'plans',
            q: { en: 'What is the difference between the plans?', ka: 'რით განსხვავდება გეგმები?' },
            shopOnly: true,
            a: { en: 'Every plan has the whole app. They differ in AI replies (Lite none, Starter 400, Business 1,200, Pro 2,800 chats a month), team size (2, 2, 5, unlimited) and AI ads advice. Prices are on the Plan page; a year costs 10 months.', ka: 'ყველა გეგმაში აპი სრულია. განსხვავდება AI პასუხები (Lite-ში არ არის; Starter 400, Business 1200, Pro 2800 ჩატი თვეში), გუნდის ზომა (2, 2, 5, შეუზღუდავი) და AI სარეკლამო რჩევები. ფასები გვერდზე „გეგმა“; წლიური გადახდა 10 თვის ფასია.' },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'payment-failed',
            q: { en: 'My payment did not go through, or the plan was not renewed.', ka: 'გადახდა არ გავიდა ან გეგმა არ განახლდა.' },
            a: { en: 'Nothing is charged for a failed payment. A renewal is retried daily up to 3 times; if it stays unpaid at the end of the period, only the AI stops.', ka: 'წარუმატებელ გადახდაზე თანხა არ ჩამოიჭრება. განახლება დღეში ერთხელ, 3-ჯერ მეორდება; თუ პერიოდის ბოლომდე გადაუხდელია, ჩერდება მხოლოდ AI.' },
            steps: { en: ['Check the card has money and allows online payments.', 'Open {Plan}.', 'Choose your plan and pay, with another card if needed.'], ka: ['შეამოწმეთ, რომ ბარათზე თანხაა და ონლაინ გადახდა ნებადართულია.', 'გახსენით {Plan}.', 'აირჩიეთ გეგმა და გადაიხადეთ, საჭიროებისას სხვა ბარათით.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'cancel',
            q: { en: 'How do I cancel?', ka: 'როგორ გავაუქმო?' },
            a: { en: 'Cancelling stops the next charge. The plan works until the paid date, and your data stays.', ka: 'გაუქმება აჩერებს შემდეგ ჩამოჭრას. გეგმა გადახდილ თარიღამდე მუშაობს და მონაცემები რჩება.' },
            steps: { en: ['Open {Plan}.', 'Press {Cancel renewal}.'], ka: ['გახსენით {Plan}.', 'დააჭირეთ {Cancel renewal}.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
    ],
};

export default section;
