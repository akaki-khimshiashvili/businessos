import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'orders',
    title: { en: 'Orders and delivery', ka: 'შეკვეთები და მიწოდება' },
    summary: { en: 'Creating, statuses, payment, returns and stock', ka: 'შექმნა, სტატუსები, გადახდა, დაბრუნება და მარაგი' },
    articles: [
        {
            id: 'new-order',
            q: { en: 'How do I add an order?', ka: 'როგორ დავამატო შეკვეთა?' },
            a: { en: 'You can fill it in yourself or start from a buyer’s chat.', ka: 'შეგიძლიათ თავად შეავსოთ ან მყიდველის ჩატიდან დაიწყოთ.' },
            steps: {
                en: ['Press {New order}.', 'Add the buyer’s name and phone.', 'Under {Items}, search your products and pick the size or color and {Quantity}.', 'Fill in {Delivery} and how they pay.', 'Press {Save order}, or {Confirm now} to also take the items from stock.'],
                ka: ['დააჭირეთ {New order}.', 'მიუთითეთ მყიდველის სახელი და ტელეფონი.', 'განყოფილებაში {Items} მოძებნეთ პროდუქტი, აირჩიეთ ზომა ან ფერი და {Quantity}.', 'შეავსეთ {Delivery} და გადახდის ფორმა.', 'დააჭირეთ {Save order}, ან {Confirm now}, რომ ნივთები მარაგიდანაც ჩამოიწეროს.'],
            },
            link: { route: 'orders.create', label: 'New order', can: 'orders' },
        },
        {
            id: 'statuses',
            q: { en: 'What do the order statuses mean?', ka: 'რას ნიშნავს შეკვეთის სტატუსები?' },
            a: { en: 'The usual path is New → Confirmed → Packed → With courier → Delivered. Cancelled is for orders that will not happen, Returned for parcels that came back.', ka: 'ჩვეულებრივი გზაა: ახალი → დადასტურებული → შეფუთული → კურიერთან → მიწოდებული. „გაუქმებული“ არშემდგარი შეკვეთისთვისაა, „დაბრუნებული“ კი უკან მოსული ამანათისთვის.' },
            steps: { en: ['Open the order.', 'Use {Next step} to move it on, or choose another step in {Show progress}.'], ka: ['გახსენით შეკვეთა.', 'გადასაყვანად გამოიყენეთ {Next step}, ან აირჩიეთ სხვა საფეხური: {Show progress}.'] },
            link: { route: 'orders.index', label: 'Orders', can: 'orders' },
        },
        {
            id: 'stock',
            q: { en: 'When is stock taken away, and when does it come back?', ka: 'როდის აკლდება მარაგი და როდის ბრუნდება?' },
            a: { en: 'Stock is taken when an order becomes Confirmed (or Packed, With courier, Delivered). It comes back when the order is moved to New, Cancelled or Returned. A new order does not reserve stock. Orders that came from Shopify are counted by Shopify.', ka: 'მარაგი აკლდება, როცა შეკვეთა „დადასტურებული“ ხდება (ან შეფუთული, კურიერთან, მიწოდებული). ბრუნდება, როცა შეკვეთა გადადის „ახალზე“, „გაუქმებულზე“ ან „დაბრუნებულზე“. ახალი შეკვეთა მარაგს არ ჯავშნის. Shopify-დან მოსული შეკვეთების მარაგს Shopify ითვლის.' },
        },
        {
            id: 'not-enough',
            q: { en: '“Not enough in stock” — I cannot confirm an order.', ka: '„მარაგში საკმარისი არ არის“: შეკვეთას ვერ ვადასტურებ.' },
            a: { en: 'The size or color in the order has fewer pieces than ordered. The order is kept as New until it is fixed.', ka: 'შეკვეთილი ზომის ან ფერის ნაშთი შეკვეთილზე ნაკლებია. შეკვეთა „ახალი“ რჩება, სანამ არ გამოსწორდება.' },
            steps: { en: ['Note which item the message names.', 'Either update its stock in {Products}, or press {Edit} on the order and change the item or quantity.', 'Confirm the order again.'], ka: ['ნახეთ, რომელ ნივთს ასახელებს შეტყობინება.', 'ან განაახლეთ მარაგი გვერდზე {Products}, ან შეკვეთაზე დააჭირეთ {Edit} და შეცვალეთ ნივთი ან რაოდენობა.', 'დაადასტურეთ შეკვეთა თავიდან.'] },
            link: { route: 'products.index', label: 'Products' },
        },
        {
            id: 'edit',
            q: { en: 'I cannot edit an order. Why?', ka: 'შეკვეთას ვერ ვარედაქტირებ. რატომ?' },
            a: { en: 'Only New, Confirmed and Packed orders can be changed. Once it has gone to the courier it is locked. If it has not really left, move it back a step first.', ka: 'იცვლება მხოლოდ ახალი, დადასტურებული და შეფუთული შეკვეთები. კურიერთან გადასვლის შემდეგ იკეტება. თუ ამანათი რეალურად არ წასულა, ჯერ საფეხური უკან დააბრუნეთ.' },
            steps: { en: ['Open the order.', 'Press {Show progress} and move it back to {Packed}.', 'Press {Edit}, change it and {Save changes}.'], ka: ['გახსენით შეკვეთა.', 'დააჭირეთ {Show progress} და დააბრუნეთ საფეხურზე {Packed}.', 'დააჭირეთ {Edit}, შეცვალეთ და {Save changes}.'] },
        },
        {
            id: 'delete',
            q: { en: 'How do I delete an order?', ka: 'როგორ წავშალო შეკვეთა?' },
            a: { en: 'An order that holds stock (Confirmed, Packed, With courier, Delivered) or is Returned cannot be deleted. Cancel it first. Staff also need the Deleting permission.', ka: 'მარაგის დამჭერი (დადასტურებული, შეფუთული, კურიერთან, მიწოდებული) და დაბრუნებული შეკვეთა არ იშლება. ჯერ გააუქმეთ. თანამშრომელს წაშლის უფლებაც სჭირდება.' },
            steps: { en: ['Open the order and move it to {Cancelled}.', 'Press {Delete order} and confirm.'], ka: ['გახსენით შეკვეთა და გადაიყვანეთ: {Cancelled}.', 'დააჭირეთ {Delete order} და დაადასტურეთ.'] },
        },
        {
            id: 'payment',
            q: { en: 'How do I mark that an order was paid, or that the courier paid me?', ka: 'როგორ მოვნიშნო, რომ შეკვეთა გადახდილია ან კურიერმა თანხა გადმომცა?' },
            a: { en: 'Prepaid orders are Not paid or Paid. Cash on delivery orders go Not paid → Cash with the courier → Cash received; marking them Delivered moves them to “Cash with the courier” by itself.', ka: 'წინასწარ გადასახდელი შეკვეთა ან გადაუხდელია, ან გადახდილი. კურიერთან გადახდისას: გადაუხდელი → თანხა კურიერთანაა → თანხა მიღებულია; „მიწოდებულზე“ გადაყვანისას თავისით ხდება „თანხა კურიერთანაა“.' },
            steps: { en: ['Open the order.', 'Find {Payment} and press the button for what happened.'], ka: ['გახსენით შეკვეთა.', 'იპოვეთ {Payment} და დააჭირეთ შესაბამის ღილაკს.'] },
        },
        {
            id: 'returned',
            q: { en: 'A buyer refused or returned a parcel. What do I do?', ka: 'მყიდველმა ამანათი არ ჩაიბარა ან დააბრუნა. რა ვქნა?' },
            a: { en: 'Mark it Returned. The stock comes back, the refusal is counted on the customer, and a lost delivery fee shows in Money.', ka: 'მონიშნეთ „დაბრუნებული“. მარაგი დაბრუნდება, უარი მომხმარებელზე დაითვლება, დაკარგული მიწოდების საფასური კი „ფინანსებში“ გამოჩნდება.' },
            steps: { en: ['Open the order (it must be {With courier} or {Delivered}).', 'Move it to {Returned}.', 'If this buyer does it often, add them to the blacklist from their page.'], ka: ['გახსენით შეკვეთა (სტატუსი უნდა იყოს {With courier} ან {Delivered}).', 'გადაიყვანეთ: {Returned}.', 'თუ ეს მყიდველი ხშირად იქცევა ასე, მისი გვერდიდან დაამატეთ შავ სიაში.'] },
        },
        {
            id: 'find',
            q: { en: 'How do I find a particular order?', ka: 'როგორ ვიპოვო კონკრეტული შეკვეთა?' },
            a: { en: 'Search by order number, phone or name, or narrow the list with filters.', ka: 'მოძებნეთ ნომრით, ტელეფონით ან სახელით, ან გაფილტრეთ სია.' },
            steps: { en: ['Open {Orders}.', 'Type in {Search by number, phone or name}.', 'Use {Filters} for payment, courier or time; {Clear filters} resets them.'], ka: ['გახსენით {Orders}.', 'ჩაწერეთ ველში {Search by number, phone or name}.', 'გადახდით, კურიერით ან დროით გასაფილტრად გამოიყენეთ {Filters}; გასუფთავება: {Clear filters}.'] },
            link: { route: 'orders.index', label: 'Orders', can: 'orders' },
        },
        {
            id: 'export',
            q: { en: 'How do I download orders as Excel?', ka: 'როგორ ჩამოვტვირთო შეკვეთები Excel-ად?' },
            a: { en: 'The file has the orders in the list you are looking at.', ka: 'ფაილში ის შეკვეთები ხვდება, რომელ სიასაც უყურებთ.' },
            steps: { en: ['Open {Orders} and set the filters you need.', 'Press {Excel}.'], ka: ['გახსენით {Orders} და დააყენეთ საჭირო ფილტრები.', 'დააჭირეთ {Excel}.'] },
            link: { route: 'orders.index', label: 'Orders', can: 'orders' },
        },
        {
            id: 'message-buyer',
            q: { en: 'How do I send the buyer the order details or my bank account?', ka: 'როგორ გავუგზავნო მყიდველს შეკვეთის დეტალები ან საბანკო ანგარიში?' },
            a: { en: 'Each order has a ready message to copy. Save your bank details first so they are included.', ka: 'ყველა შეკვეთას აქვს მზა ტექსტი დასაკოპირებლად. საბანკო რეკვიზიტები ჯერ შეინახეთ, რომ ტექსტში მოხვდეს.' },
            steps: { en: ['Add {Bank details for buyers} in {Shop details}.', 'Open the order and find {Message to the buyer}.', 'Press {Copy the message} and send it.'], ka: ['შეავსეთ {Bank details for buyers} გვერდზე {Shop details}.', 'გახსენით შეკვეთა და იპოვეთ {Message to the buyer}.', 'დააჭირეთ {Copy the message} და გაუგზავნეთ.'] },
        },
    ],
};

export default section;
