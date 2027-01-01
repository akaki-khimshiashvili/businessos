import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'clinic',
    title: { en: 'Calendar and doctors', ka: 'კალენდარი და ექიმები' },
    summary: { en: 'Appointments, working hours, booking rules and clinic plans', ka: 'ვიზიტები, სამუშაო საათები, ჩაწერის წესები და კლინიკის ტარიფები' },
    articles: [
        {
            id: 'book',
            q: { en: 'How do I book, move or cancel a visit?', ka: 'როგორ ჩავწერო, გადავიტანო ან გავაუქმო ვიზიტი?' },
            a: { en: 'Everything happens in the calendar. A time that is taken or outside working hours is refused; your team can still book it anyway.', ka: 'ყველაფერი კალენდარში კეთდება. დაკავებულ ან სამუშაო საათების გარეთა დროზე ჩაწერა არ ხერხდება, თუმცა თქვენს გუნდს მაინც შეუძლია ჩაწეროს.' },
            steps: {
                en: ['Open {Calendar} and press an empty place in a doctor’s column, or {New appointment}.', 'To move or cancel, press the visit, then {Move or change} or {Cancel the visit}.'],
                ka: ['გახსენით {Calendar} და დააჭირეთ ცარიელ ადგილს ექიმის სვეტში, ან ღილაკს {New appointment}.', 'გადასატანად ან გასაუქმებლად დააჭირეთ ვიზიტს, შემდეგ {Move or change} ან {Cancel the visit}.'],
            },
            link: { route: 'calendar.index', label: 'Calendar' },
        },
        {
            id: 'status',
            q: { en: 'How do I mark that a visit is done or the patient did not come?', ka: 'როგორ მოვნიშნო, რომ ვიზიტი დასრულდა ან პაციენტი არ მოვიდა?' },
            forDoctors: true,
            a: { en: 'Press the visit in {Calendar} and choose {Visit done} or {Did not come}. You can also write a note on the visit. Visits nobody marked are marked as done automatically at midnight; if someone did not come, you can still press {Did not come} later. A month after the visit it is deleted from the calendar. The totals in {Money} stay, and a clinic also keeps the service, the date and the doctor in the patient’s history.', ka: 'დააჭირეთ ვიზიტს გვერდზე {Calendar} და აირჩიეთ {Visit done} ან {Did not come}. ვიზიტზე ჩანაწერის დამატებაც შეგიძლიათ. მოუნიშნავი ვიზიტები შუაღამისას ავტომატურად მოინიშნება დასრულებულად; თუ ვინმე არ მოვიდა, {Did not come} მოგვიანებითაც შეგიძლიათ დააჭიროთ. ვიზიტიდან ერთ თვეში ის კალენდრიდან იშლება. რჩება ჯამები გვერდზე {Money}, კლინიკას კი პაციენტის ისტორიაში სერვისი, თარიღი და ექიმიც ენახება.' },
            link: { route: 'calendar.index', label: 'Calendar' },
        },
        {
            id: 'patient-history',
            q: { en: 'Where do I see what a patient had done before?', ka: 'სად ვნახო, რა ჩაუტარდა პაციენტს ადრე?' },
            clinicOnly: true,
            forDoctors: true,
            a: { en: 'Press the visit in {Calendar}: {Done here before} lists each service with its date and doctor, also for the doctor who sees the patient now. A month after a visit its notes, price and time are deleted and only these three things stay. If one phone number booked for several people, a visit shows only that person’s services. The owner can delete a patient’s history together with all their data.', ka: 'დააჭირეთ ვიზიტს გვერდზე {Calendar}: სია {Done here before} აჩვენებს თითოეულ სერვისს თარიღითა და ექიმით. მას ის ექიმიც ხედავს, ვინც პაციენტს ახლა იღებს. ვიზიტიდან ერთ თვეში შენიშვნები, ფასი და საათი იშლება და მხოლოდ ეს სამი რამ რჩება. თუ ერთი ნომრით რამდენიმე ადამიანი ჩაეწერა, ვიზიტზე მხოლოდ იმ ადამიანის სერვისები ჩანს. მფლობელს შეუძლია პაციენტის ისტორია მის ყველა მონაცემთან ერთად წაშალოს.' },
            link: { route: 'calendar.index', label: 'Calendar' },
        },
        {
            id: 'sick',
            q: { en: 'A doctor is sick or away. What happens to their visits?', ka: 'ექიმი ავადაა ან არ იქნება. რა ემართება მის ვიზიტებს?' },
            forDoctors: true,
            a: { en: 'Add time off (a doctor presses {I will be away}). Nothing is deleted: the visits are marked as needing attention, and {Sort them out} suggests another doctor or time for each. A new time is set only after the patient agrees.', ka: 'დაამატეთ გაცდენა (ექიმი აჭერს {I will be away}). არაფერი იშლება: ვიზიტები მოინიშნება როგორც ყურადღების საჭირო, ხოლო {Sort them out} თითოეულს სხვა ექიმს ან დროს შესთავაზებს. ახალი დრო მხოლოდ პაციენტის თანხმობის შემდეგ ინიშნება.' },
            link: { route: 'calendar.index', label: 'Calendar' },
        },
        {
            id: 'doctors',
            q: { en: 'How do I add a doctor and set their hours?', ka: 'როგორ დავამატო ექიმი და მივუთითო მისი საათები?' },
            a: { en: 'Only the owner can do this. A doctor without hours of their own follows the clinic’s opening hours.', ka: 'ამის გაკეთება მხოლოდ მფლობელს შეუძლია. ექიმი, რომელსაც საკუთარი საათები არ აქვს, კლინიკის სამუშაო საათებით მუშაობს.' },
            steps: {
                en: ['Open {Doctors} and press {Invite a doctor}. They get their own login and calendar when they accept.', 'They choose their services, hours and photo when they set up their profile.', 'You can still change their {Hours} and time off here.'],
                ka: ['გახსენით {Doctors} და დააჭირეთ {Invite a doctor}. მიღებისას მას საკუთარი შესვლა და კალენდარი ექნება.', 'სერვისებს, საათებსა და ფოტოს პროფილის მოწყობისას თავად აირჩევს.', 'მისი {Hours} და გაცდენების შეცვლა აქაც შეგიძლიათ.'],
            },
            link: { route: 'doctors.index', label: 'Doctors', can: 'manageShop' },
        },
        {
            id: 'groups',
            q: { en: 'Can two services be booked as one visit, or put on sale?', ka: 'შეიძლება ორი სერვისი ერთ ვიზიტად ჩაიწეროს ან ფასდაკლება გაკეთდეს?' },
            a: { en: 'Yes. A group is several services sold as one: it has its own price and length, and one person does all of it in one visit. To put a service or group on sale, open it and press {Sale}. Only the owner can change prices. After a change, press {Publish} on your website so its booking window shows it too.', ka: 'დიახ. კომპლექსი რამდენიმე სერვისია ერთად: მას თავისი ფასი და ხანგრძლივობა აქვს და ყველაფერს ერთი ადამიანი აკეთებს ერთ ვიზიტზე. ფასდაკლებისთვის გახსენით სერვისი ან კომპლექსი და დააჭირეთ {Sale}. ფასის შეცვლა მხოლოდ მფლობელს შეუძლია. ცვლილების შემდეგ ვებსაიტზე დააჭირეთ {Publish}, რომ ჩაწერის ფანჯარამაც აჩვენოს.' },
            steps: {
                en: ['Open {Services} and press {Add group}.', 'Give it a name, pick at least two services, check the price and length, and choose who does it.', 'Press {Save}.'],
                ka: ['გახსენით {Services} და დააჭირეთ {Add group}.', 'დაარქვით სახელი, აირჩიეთ მინიმუმ ორი სერვისი, შეამოწმეთ ფასი და ხანგრძლივობა და აირჩიეთ, ვინ აკეთებს.', 'დააჭირეთ {Save}.'],
            },
            link: { route: 'services.index', label: 'Services', can: 'manageShop' },
        },
        {
            id: 'rules',
            q: { en: 'How far ahead can patients book?', ka: 'რამდენი ხნით ადრე შეუძლიათ პაციენტებს ჩაწერა?' },
            a: { en: 'You decide in {Booking settings}: how many days ahead, the shortest notice, whether your team confirms each booking, and how late a patient may cancel. These limits are for patients only.', ka: 'ამას თქვენ წყვეტთ გვერდზე {Booking settings}: რამდენი დღით ადრე, მინიმუმ რამდენი ხნით ადრე, სჭირდება თუ არა ჩაწერას თქვენი გუნდის დადასტურება და როდემდე შეუძლია პაციენტს გაუქმება. ეს შეზღუდვები მხოლოდ პაციენტებს ეხება.' },
            link: { route: 'booking.settings', label: 'Booking settings', can: 'manageShop' },
        },
        {
            id: 'finances',
            q: { en: 'How are income and profit counted?', ka: 'როგორ ითვლება შემოსავალი და მოგება?' },
            a: { en: 'Income is the price of visits marked {Visit done}, on the day of the visit. Cancelled visits and people who did not come are not income. Profit is income minus the expenses you add. {Money} shows the whole clinic; choose a doctor there to see only theirs. If a visit cost a different amount, open it in the calendar and change {Price of the visit}.', ka: 'შემოსავალი არის იმ ვიზიტების ფასი, რომლებიც მონიშნულია როგორც {Visit done}, ვიზიტის დღით. გაუქმებული და გაცდენილი ვიზიტები შემოსავალში არ ითვლება. მოგება არის შემოსავალს მინუს თქვენი დამატებული ხარჯები. {Money} მთელ კლინიკას აჩვენებს; იქვე აირჩიეთ ექიმი, რომ მხოლოდ მისი მონაცემები ნახოთ. თუ ვიზიტი სხვა თანხა დაჯდა, გახსენით ის კალენდარში და შეცვალეთ {Price of the visit}.' },
            steps: {
                en: ['After each visit press {Visit done} or {Did not come}.', 'Open {Money}, then {Expenses}, and add rent, salaries and other costs.', 'For one doctor’s cost, choose them under {Whose cost}.'],
                ka: ['ყოველი ვიზიტის შემდეგ დააჭირეთ {Visit done} ან {Did not come}.', 'გახსენით {Money}, შემდეგ {Expenses} და დაამატეთ ქირა, ხელფასები და სხვა ხარჯები.', 'ერთი ექიმის ხარჯისთვის აირჩიეთ ის ველში {Whose cost}.'],
            },
            link: { route: 'money.index', label: 'Money', can: 'viewFinancials' },
        },
        {
            id: 'own-finances',
            q: { en: 'Can a doctor see their own income?', ka: 'შეუძლია ექიმს საკუთარი შემოსავლის ნახვა?' },
            forDoctors: true,
            a: { en: 'Yes, on {My finances}: the income from their own visits, how many were done and who did not come. They never see colleagues’ numbers, expenses or profit. The owner can switch this off for a doctor in {Team}, with {Own finances}.', ka: 'დიახ, გვერდზე {My finances}: საკუთარი ვიზიტების შემოსავალი, დასრულებული ვიზიტების რაოდენობა და ვინ არ მოვიდა. კოლეგების მონაცემებს, ხარჯებსა და მოგებას ვერ ხედავს. მფლობელს შეუძლია ეს ექიმს გამოურთოს გვერდზე {Team}, ჩამრთველით {Own finances}.' },
            link: { route: 'money.mine', label: 'My finances' },
        },
        {
            id: 'plans',
            q: { en: 'How do clinic plans differ?', ka: 'რით განსხვავდება კლინიკის ტარიფები?' },
            a: { en: 'Every plan has the whole app. They differ in the number of active doctors, team seats and AI replies a month. A doctor’s own login never takes a team seat. The price is agreed with you: write to us from {Help and ideas}.', ka: 'ყველა ტარიფში მთელი აპია. განსხვავდება აქტიური ექიმების რაოდენობა, გუნდის ადგილები და თვიური AI პასუხები. ექიმის საკუთარი შესვლა გუნდის ადგილს არ იკავებს. ფასზე ვთანხმდებით თქვენთან: მოგვწერეთ გვერდიდან {Help and ideas}.' },
            link: { route: 'settings.plan', label: 'Plan', can: 'manageShop' },
        },
    ],
};

export default section;
