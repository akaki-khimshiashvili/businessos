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
            a: { en: 'Every plan has the whole app. They differ in AI replies (Starter 6,000, Business 12,000, Pro 20,000 replies a month), products for sale at once (60, 150, 350) and team size (2, 5, unlimited). Prices are on the Plan page; a year costs 10 months.', ka: 'ყველა გეგმაში აპი სრულია. განსხვავდება AI პასუხები (Starter 6 000, Business 12 000, Pro 20 000 პასუხი თვეში), ერთდროულად გასაყიდი პროდუქტი (60, 150, 350) და გუნდის ზომა (2, 5, შეუზღუდავი). ფასები გვერდზე „გეგმა“; წლიური გადახდა 10 თვის ფასია.' },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'payment-failed',
            q: { en: 'My payment did not go through, or the plan was not renewed.', ka: 'გადახდა არ გავიდა ან გეგმა არ განახლდა.' },
            a: { en: 'Nothing is charged for a failed payment. A renewal is first tried 3 days before the plan ends and then daily, up to 4 times. The AI keeps working until the paid date; if the plan is still unpaid then, only the AI stops.', ka: 'წარუმატებელ გადახდაზე თანხა არ ჩამოიჭრება. განახლებას პირველად გეგმის დასრულებამდე 3 დღით ადრე ვცდით, შემდეგ დღეში ერთხელ, სულ 4-ჯერ. AI გადახდილ თარიღამდე მუშაობს; თუ მანამდე არ გადაიხდა, ჩერდება მხოლოდ AI.' },
            steps: { en: ['Check the card has money and allows online payments.', 'Open {Plan}.', 'Press {Change card} to renew from another card. If the plan has already ended, choose a plan and pay.'], ka: ['შეამოწმეთ, რომ ბარათზე თანხაა და ონლაინ გადახდა ნებადართულია.', 'გახსენით {Plan}.', 'სხვა ბარათიდან გასაგრძელებლად დააჭირეთ {Change card}. თუ გეგმა უკვე დასრულდა, აირჩიეთ გეგმა და გადაიხადეთ.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'card',
            q: { en: 'How do I add, change or remove my card?', ka: 'როგორ დავამატო, შევცვალო ან წავშალო ბარათი?' },
            a: { en: 'Your plan renews from the saved card, charged 3 days before the plan ends. You can add, change or remove it at any time. While a card is being added, a small amount is held for a moment and released. Without a card nothing is charged automatically.', ka: 'გეგმა შენახული ბარათიდან განახლდება, თანხა ჩამოიჭრება გეგმის დასრულებამდე 3 დღით ადრე. ბარათის დამატება, შეცვლა ან წაშლა ნებისმიერ დროს შეგიძლიათ. დამატებისას მცირე თანხა წამიერად იბლოკება და თავისუფლდება. ბარათის გარეშე ავტომატურად არაფერი ჩამოიჭრება.' },
            steps: { en: ['Open {Plan}.', 'Under {Payment card}, press {Add a card}, {Change card} or {Remove}.'], ka: ['გახსენით {Plan}.', 'განყოფილებაში {Payment card} დააჭირეთ {Add a card}, {Change card} ან {Remove}.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'refund',
            q: { en: 'Can I get my money back?', ka: 'შემიძლია თანხის დაბრუნება?' },
            a: { en: 'Yes, the full amount of your last payment, within 24 hours of paying. It goes back to the card you paid with. What that payment gave you (the plan period or the extra AI replies) is taken back, and the plan does not renew. After 24 hours payments are not refunded.', ka: 'დიახ, ბოლო გადახდის სრული თანხა, გადახდიდან 24 საათში. თანხა ბრუნდება იმ ბარათზე, რომლითაც გადაიხადეთ. რაც ამ გადახდით მიიღეთ (გეგმის პერიოდი ან დამატებითი AI პასუხები), უქმდება და გეგმა აღარ განახლდება. 24 საათის შემდეგ თანხა არ ბრუნდება.' },
            steps: { en: ['Open {Plan}.', 'Press {Get a full refund}. It is shown while the 24 hours last.'], ka: ['გახსენით {Plan}.', 'დააჭირეთ {Get a full refund}. ღილაკი 24 საათის განმავლობაში ჩანს.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
        {
            id: 'cancel',
            q: { en: 'How do I cancel?', ka: 'როგორ გავაუქმო?' },
            a: { en: 'Cancelling stops the next charge. The plan and the AI work until the paid date; on that day we tell you it has ended and only the AI stops. Your data stays, and you can buy a plan again any time: it starts from that day.', ka: 'გაუქმება აჩერებს შემდეგ ჩამოჭრას. გეგმა და AI გადახდილ თარიღამდე მუშაობს; იმ დღეს გაცნობებთ, რომ გეგმა დასრულდა, და ჩერდება მხოლოდ AI. მონაცემები რჩება, გეგმის ხელახლა ყიდვა კი ნებისმიერ დროს შეგიძლიათ: ის იმ დღიდან დაიწყება.' },
            steps: { en: ['Open {Plan}.', 'Press {Cancel plan} and confirm.'], ka: ['გახსენით {Plan}.', 'დააჭირეთ {Cancel plan} და დაადასტურეთ.'] },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
    ],
};

export default section;
