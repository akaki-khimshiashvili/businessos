import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'customers',
    title: { en: 'Customers', ka: 'მომხმარებლები' },
    summary: { en: 'Buyer records, blacklist, restock requests', ka: 'მყიდველები, შავი სია, მარაგის მომლოდინეები' },
    articles: [
        {
            id: 'add',
            q: { en: 'Do I have to add customers by hand?', ka: 'მომხმარებლების ხელით დამატება მიწევს?' },
            a: { en: 'No. Orders and chats create them. You can also add one yourself.', ka: 'არა. ისინი შეკვეთებიდან და ჩატებიდან ჩნდებიან. ხელითაც შეგიძლიათ დაამატოთ.' },
            steps: { en: ['Open {Customers}.', 'Press {Add customer}.', 'Fill in the name and phone, then {Save}.'], ka: ['გახსენით {Customers}.', 'დააჭირეთ {Add customer}.', 'შეავსეთ სახელი და ტელეფონი, შემდეგ {Save}.'] },
            link: { route: 'customers.index', label: 'Customers', can: 'customers' },
        },
        {
            id: 'potential',
            q: { en: 'What is a potential customer?', ka: 'ვინ არის პოტენციური მომხმარებელი?' },
            a: { en: 'Someone who wrote to you but has not bought yet. People who write several times are saved automatically.', ka: 'ვინც მოგწერათ, მაგრამ ჯერ არ უყიდია. ვინც რამდენჯერმე მოგწერთ, ავტომატურად ინახება.' },
            steps: { en: ['To save one from a chat, press {Save as potential customer}.', 'Open {Customers} and choose {Potential} to see them all.'], ka: ['ჩატიდან შესანახად დააჭირეთ {Save as potential customer}.', 'ყველას სანახავად გახსენით {Customers} და აირჩიეთ {Potential}.'] },
            link: { route: 'customers.index', label: 'Customers', can: 'customers' },
        },
        {
            id: 'leads',
            q: { en: 'What do Hot and Warm mean?', ka: 'რას ნიშნავს „ცხელი“ და „თბილი“?' },
            a: { en: 'They show how close someone who wrote is to buying. {Hot}: ready to order or gave a phone number. {Warm}: asking about a price, a size or a product. The AI assistant marks them as it reads the chat, and you can change the mark in the chat; your choice stays. An order turns them into a customer. {Write to them} lists hot leads with no message for a day.', ka: 'ჩანს, რამდენად ახლოს არის ყიდვასთან ის, ვინც მოგწერათ. {Hot}: მზად არის შესაკვეთად ან ნომერი დატოვა. {Warm}: ფასს, ზომას ან პროდუქტს კითხულობს. ნიშანს AI ასისტენტი სვამს ჩატის კითხვისას, თქვენ კი ჩატში შეცვლით და თქვენი არჩევანი დარჩება. შეკვეთის შემდეგ ადამიანი მომხმარებელი ხდება. {Write to them} აჩვენებს ცხელ ლიდებს, ვისთანაც ერთი დღეა მიმოწერა არ ყოფილა.' },
            link: { route: 'customers.index', label: 'Customers', can: 'customers' },
        },
        {
            id: 'history',
            q: { en: 'Where do I see what a buyer ordered before?', ka: 'სად ვნახო, რა შეუკვეთია მყიდველს ადრე?' },
            a: { en: 'The customer page shows order history, what they spent, refused deliveries, usual size and notes.', ka: 'მომხმარებლის გვერდზე ჩანს შეკვეთების ისტორია, დახარჯული თანხა, უარები, ჩვეული ზომა და შენიშვნები.' },
            steps: { en: ['Open {Customers}.', 'Search by phone, name or Instagram.', 'Tap the person.'], ka: ['გახსენით {Customers}.', 'მოძებნეთ ტელეფონით, სახელით ან Instagram-ით.', 'დააჭირეთ სასურველს.'] },
            link: { route: 'customers.index', label: 'Customers', can: 'customers' },
        },
        {
            id: 'blacklist',
            q: { en: 'How do I blacklist a buyer who never picks up?', ka: 'როგორ დავამატო შავ სიაში მყიდველი, რომელიც არ პასუხობს ზარს?' },
            a: { en: 'The AI assistant will not answer a blacklisted buyer, and new orders warn you about them.', ka: 'შავ სიაში მყოფს AI ასისტენტი არ პასუხობს, ახალი შეკვეთისას კი გაფრთხილებას ნახავთ.' },
            steps: { en: ['Open the customer.', 'Press {Add to blacklist} and, if you like, give a reason.', 'To undo it, press {Remove from blacklist}.'], ka: ['გახსენით მომხმარებელი.', 'დააჭირეთ {Add to blacklist} და სურვილისამებრ მიუთითეთ მიზეზი.', 'გასაუქმებლად დააჭირეთ {Remove from blacklist}.'] },
        },
        {
            id: 'restock',
            q: { en: 'Buyers asked for a sold-out size. How do I tell them it is back?', ka: 'მყიდველები გაყიდულ ზომას ითხოვდნენ. როგორ შევატყობინო, რომ მოვიდა?' },
            a: { en: 'They are kept in the restock list. Once you add stock, they move to “Back, to tell”.', ka: 'ისინი მომლოდინეთა სიაშია. მარაგის დამატების შემდეგ გადადიან ჯგუფში „მარაგშია, შესატყობინებელი“.' },
            steps: { en: ['Add the stock to the product.', 'Open {Customers}, then {Waiting for restock}.', 'Under {Back, to tell}, send each buyer the message.'], ka: ['დაამატეთ მარაგი პროდუქტს.', 'გახსენით {Customers}, შემდეგ {Waiting for restock}.', 'ჯგუფში {Back, to tell} თითოეულს გაუგზავნეთ შეტყობინება.'] },
            link: { route: 'customers.waiting', label: 'Waiting for restock', can: 'customers' },
        },
        {
            id: 'delete',
            q: { en: 'How do I delete a customer?', ka: 'როგორ წავშალო მომხმარებელი?' },
            a: { en: 'Deleting cannot be undone. Staff need both the Customers and Deleting permissions.', ka: 'წაშლა შეუქცევადია. თანამშრომელს სჭირდება „მომხმარებლებისა“ და „წაშლის“ უფლება.' },
            steps: { en: ['Open the customer.', 'Press {Delete customer} and confirm.'], ka: ['გახსენით მომხმარებელი.', 'დააჭირეთ {Delete customer} და დაადასტურეთ.'] },
        },
    ],
};

export default section;
