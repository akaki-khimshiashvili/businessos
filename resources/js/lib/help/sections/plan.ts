import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'plan',
    title: { en: 'Plan and payments', ka: 'გეგმა და გადახდა' },
    summary: { en: 'Trial, AI replies, paying, cancelling', ka: 'საცდელი პერიოდი, AI პასუხები, გადახდა, გაუქმება' },
    articles: [
        {
            id: 'trial',
            q: { en: 'How does the free trial work?', ka: 'როგორ მუშაობს უფასო საცდელი პერიოდი?' },
            shopOnly: true,
            a: { en: '14 days with 4,000 AI replies in all. When either runs out, only the AI pauses; orders, chats and everything else keep working. One trial per phone number.', ka: '14 დღე და სულ 4 000 AI პასუხი. როცა რომელიმე ამოიწურება, ჩერდება მხოლოდ AI; შეკვეთები, ჩატები და დანარჩენი მუშაობს. ერთ ტელეფონის ნომერზე ერთი საცდელი პერიოდი.' },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'ai-reply',
            q: { en: 'What counts as one AI reply?', ka: 'რა ითვლება ერთ AI პასუხად?' },
            a: { en: 'Every answer the AI assistant sends a buyer counts as one, and so does every AI suggestion your team gets in a chat. Messages the app writes itself (handover notes, product photos, bank transfer details, order confirmations) do not count.', ka: 'AI ასისტენტის ყოველი პასუხი მყიდველს ერთ AI პასუხად ითვლება, ისევე როგორც ყოველი AI შემოთავაზება, რომელსაც თქვენი გუნდი ჩატში იღებს. აპის მიერ თავად გაგზავნილი შეტყობინებები (გუნდისთვის გადაცემის შესახებ, პროდუქტის ფოტოები, საბანკო რეკვიზიტები, შეკვეთის დადასტურება) არ ითვლება.' },
        },
        {
            id: 'used-up',
            q: { en: 'My AI replies ran out. What now?', ka: 'AI პასუხები ამომეწურა. რა ვქნა?' },
            a: { en: 'The assistant stops at once and your team answers; a buyer it was talking to is told a person will reply. You can add 2,000 extra replies (they never expire and are used after the plan’s monthly ones), or move to a bigger plan.', ka: 'ასისტენტი მაშინვე ჩერდება და მყიდველებს გუნდი პასუხობს; ვისაც ასისტენტი უკვე ესაუბრებოდა, მას ეცნობება, რომ ადამიანი უპასუხებს. შეგიძლიათ დაამატოთ 2 000 პასუხი (ვადა არ გასდით და გეგმის თვიური პასუხების შემდეგ იხარჯება) ან გადახვიდეთ უფრო დიდ გეგმაზე.' },
            steps: { en: ['Open {AI assistant}.', 'Under {Limits}, add extra replies, or open {Plan} for a bigger plan.'], ka: ['გახსენით {AI assistant}.', 'განყოფილებაში {Limits} დაამატეთ პასუხები, ან უფრო დიდი პაკეტისთვის გახსენით {Plan}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'plans',
            q: { en: 'What is the difference between the plans?', ka: 'რით განსხვავდება გეგმები?' },
            shopOnly: true,
            a: { en: 'Every plan has the whole app. They differ in AI replies (Starter 8,000, Business 30,000, Pro 60,000 replies a month), products for sale at once (60, 150, 350), team size (2, 5, unlimited) and AI ads advice. Prices are on the Plan page; a year costs 10 months.', ka: 'ყველა გეგმაში აპი სრულია. განსხვავდება AI პასუხები (Starter 8 000, Business 30 000, Pro 60 000 პასუხი თვეში), ერთდროულად გასაყიდი პროდუქტი (60, 150, 350), გუნდის ზომა (2, 5, შეუზღუდავი) და AI სარეკლამო რჩევები. ფასები გვერდზე „გეგმა“; წლიური გადახდა 10 თვის ფასია.' },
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
