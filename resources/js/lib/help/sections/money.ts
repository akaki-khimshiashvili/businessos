import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'money',
    title: { en: 'Money and expenses', ka: 'ფინანსები და ხარჯები' },
    summary: { en: 'How profit is counted, expenses, tax limit', ka: 'როგორ ითვლება მოგება, ხარჯები, საგადასახადო ზღვარი' },
    articles: [
        {
            id: 'profit',
            q: { en: 'How is revenue and profit counted?', ka: 'როგორ ითვლება შემოსავალი და მოგება?' },
            a: { en: 'Revenue is the items (minus discounts) of orders delivered in the period. Delivery fees go to the courier and are not counted. Profit is revenue minus product cost, lost delivery on returns, and expenses.', ka: 'შემოსავალი არის პერიოდში მიწოდებული შეკვეთების ნივთების თანხა (ფასდაკლების გამოკლებით). მიწოდების საფასური კურიერისაა და არ ითვლება. მოგება = შემოსავალს მინუს თვითღირებულება, დაბრუნებებზე დაკარგული მიწოდება და ხარჯები.' },
            link: { route: 'money.index', label: 'Money', can: 'viewFinancials' },
        },
        {
            id: 'zero',
            q: { en: 'Why is revenue zero when I have orders?', ka: 'შეკვეთები მაქვს, შემოსავალი კი ნულია. რატომ?' },
            a: { en: 'Only delivered orders count, and the profit is right only when products have a cost price.', ka: 'ითვლება მხოლოდ მიწოდებული შეკვეთები, მოგება კი სწორია, თუ პროდუქტებს თვითღირებულება აქვს.' },
            steps: { en: ['Move finished orders to {Delivered}.', 'Check the period ({Week}, {Month}, {Year}).', 'Add {Cost price} to your products.'], ka: ['ჩაბარებული შეკვეთები გადაიყვანეთ: {Delivered}.', 'შეამოწმეთ პერიოდი ({Week}, {Month}, {Year}).', 'პროდუქტებს დაამატეთ {Cost price}.'] },
            link: { route: 'orders.index', label: 'Orders', can: 'orders' },
        },
        {
            id: 'expense',
            q: { en: 'How do I record an expense or a monthly cost like rent?', ka: 'როგორ ჩავწერო ხარჯი ან ყოველთვიური გადასახადი, მაგალითად ქირა?' },
            a: { en: 'One-time costs are recorded once. Repeating ones can be weekly, monthly, quarterly or yearly and remind you when due.', ka: 'ერთჯერადი ხარჯი ერთხელ იწერება. განმეორებადი შეიძლება იყოს ყოველკვირეული, ყოველთვიური, კვარტალური ან წლიური და ვადის დადგომას შეგახსენებთ.' },
            steps: { en: ['Open {Money}, then {Expenses}.', 'Press {Add expense}.', 'Choose {One-time} or {Repeating cost}.', 'Fill in the amount, category and date, then {Save}.'], ka: ['გახსენით {Money}, შემდეგ {Expenses}.', 'დააჭირეთ {Add expense}.', 'აირჩიეთ {One-time} ან {Repeating cost}.', 'შეავსეთ თანხა, კატეგორია და თარიღი, შემდეგ {Save}.'] },
            link: { route: 'money.expenses', label: 'Expenses', can: 'viewFinancials' },
        },
        {
            id: 'recurring',
            q: { en: 'A repeating cost is due. What do I press?', ka: 'განმეორებადი ხარჯის ვადა დადგა. რას დავაჭირო?' },
            a: { en: '“Mark paid” records it as an expense and moves to the next date. “Skip this one” moves on without recording.', ka: '„გადახდილად მონიშვნა“ ხარჯად წერს და შემდეგ თარიღზე გადადის. გამოტოვება ჩაწერის გარეშე გადადის.' },
            steps: { en: ['Open {Expenses}.', 'On the cost, press {Mark paid} or {Skip this one}.'], ka: ['გახსენით {Expenses}.', 'ხარჯთან დააჭირეთ {Mark paid} ან {Skip this one}.'] },
            link: { route: 'money.expenses', label: 'Expenses', can: 'viewFinancials' },
        },
        {
            id: 'tax',
            q: { en: 'What is the turnover and 1% tax limit tile?', ka: 'რას აჩვენებს ბრუნვისა და 1%-იანი გადასახადის ზღვრის ბლოკი?' },
            a: { en: 'It adds up everything buyers paid on delivered orders this calendar year against the yearly limit (500,000 GEL) and warns you when you get close. It is a guide, not tax advice: check with your accountant.', ka: 'ის აჯამებს კალენდარულ წელს მიწოდებულ შეკვეთებზე მყიდველების გადახდილ თანხას წლიურ ზღვართან (500 000 ₾) და გაფრთხილებთ, როცა უახლოვდებით. ეს საორიენტაციოა და საგადასახადო კონსულტაციას არ ცვლის: ჰკითხეთ ბუღალტერს.' },
            link: { route: 'money.index', label: 'Money', can: 'viewFinancials' },
        },
        {
            id: 'export',
            q: { en: 'How do I send my figures to an accountant?', ka: 'როგორ გავუგზავნო მონაცემები ბუღალტერს?' },
            a: { en: 'Download the period as an Excel file.', ka: 'ჩამოტვირთეთ პერიოდი Excel ფაილად.' },
            steps: { en: ['Open {Money}.', 'Choose the period.', 'Press {Excel}.'], ka: ['გახსენით {Money}.', 'აირჩიეთ პერიოდი.', 'დააჭირეთ {Excel}.'] },
            link: { route: 'money.index', label: 'Money', can: 'viewFinancials' },
        },
    ],
};

export default section;
