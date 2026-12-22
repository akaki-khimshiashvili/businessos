import { createContext, useCallback, useContext } from 'react';

export type Lang = 'ka' | 'en';

/** The website's own words (the shop's texts and product names come as they were typed). Georgian first. */
const KA: Record<string, string> = {
    All: 'ყველა',
    Search: 'ძებნა',
    'Search products': 'პროდუქტის ძებნა',
    Filters: 'ფილტრები',
    Filter: 'ფილტრი',
    Sort: 'დალაგება',
    Popular: 'პოპულარული',
    Newest: 'ახალი',
    'Price: low to high': 'ფასი: ზრდით',
    'Price: high to low': 'ფასი: კლებით',
    'In stock only': 'მხოლოდ მარაგში არსებული',
    Price: 'ფასი',
    From: 'დან',
    To: 'მდე',
    'Clear all': 'გასუფთავება',
    'Show :count': 'ჩვენება (:count)',
    ':count items': ':count ნივთი',
    'Nothing matches these filters.': 'ამ ფილტრებით ვერაფერი მოიძებნა.',
    'Sold out': 'ამოიწურა',
    'Few left': 'ცოტაა დარჩენილი',
    Sale: 'ფასდაკლება',
    New: 'ახალი',
    'Order on Instagram': 'შეკვეთა Instagram-ზე',
    'Order on Messenger': 'შეკვეთა Messenger-ში',
    'Order on WhatsApp': 'შეკვეთა WhatsApp-ში',
    'Copy link': 'ბმულის კოპირება',
    Share: 'გაზიარება',
    'Link copied. Paste it in the chat, so we know which item you want.': 'ბმული დაკოპირდა. ჩასვით ჩატში, რომ ვიცოდეთ, რომელი ნივთი გსურთ.',
    'Link copied': 'ბმული დაკოპირდა',
    'Pressing a button copies this item\'s link and opens a chat with us. Paste it there.': 'ღილაკზე დაჭერით ნივთის ბმული კოპირდება და იხსნება ჩატი ჩვენთან. ჩასვით იქ.',
    'Pick :option': 'აირჩიეთ :option',
    'Not available in this combination': 'ასეთი კომბინაცია არ არის',
    'More in :category': 'მეტი: :category',
    'You may also like': 'შეიძლება მოგეწონოთ',
    Back: 'უკან',
    'All products': 'ყველა პროდუქტი',
    Delivery: 'მიწოდება',
    'Delivery :amount': 'მიწოდება :amount',
    'Delivery across Georgia': 'მიწოდება მთელ საქართველოში',
    'Delivery available': 'მიწოდება ხელმისაწვდომია',
    Payment: 'გადახდა',
    Returns: 'დაბრუნება',
    'Returns accepted': 'დაბრუნება შესაძლებელია',
    'No returns': 'დაბრუნება არ ხდება',
    'Write to us': 'მოგვწერეთ',
    About: 'ჩვენ შესახებ',
    cod: 'ნაღდი ანგარიშსწორება მიტანისას',
    bank_transfer: 'საბანკო გადარიცხვა',
    prepaid_link: 'ბარათით, ბმულით',
    cash: 'ნაღდი ფული',
    'Hello! I would like to order:': 'გამარჯობა! მინდა შევუკვეთო:',
    'Closed for now': 'დროებით დახურულია',
    'The shop is not taking orders on this website right now. Write to us directly.': 'მაღაზია ამ საიტზე შეკვეთებს ახლა არ იღებს. მოგვწერეთ პირდაპირ.',
    'Could not load the latest prices. Showing saved ones.': 'ბოლო ფასები ვერ ჩაიტვირთა. ნაჩვენებია შენახული.',
    'Made with BusinessOS': 'შექმნილია BusinessOS-ით',
    'Browse the collection': 'კოლექციის ნახვა',
    'Item not found': 'ნივთი ვერ მოიძებნა',
    'It may have sold out or been removed.': 'შესაძლოა ამოიწურა ან წაიშალა.',
    Close: 'დახურვა',
    Language: 'ენა',
    'Bestsellers': 'ყველაზე გაყიდვადი',
    'New in': 'სიახლეები',
    Home: 'მთავარი',
    Category: 'კატეგორია',
    Products: 'პროდუქცია',
    Cancel: 'გაუქმება',
    'All results for “:query”': 'ყველა შედეგი: „:query“',
    'Popular right now': 'ახლა პოპულარული',
    'Check the spelling, or try a shorter word.': 'შეამოწმეთ მართლწერა ან სცადეთ უფრო მოკლე სიტყვა.',
    Menu: 'მენიუ',
    'Zoom in': 'გადიდება',
    'Zoom out': 'დაპატარავება',
    Zoom: 'გადიდება',
    Fit: 'მთლიანად',
    City: 'ქალაქი',
    'Payment method': 'გადახდის მეთოდი',
    'Street, building, apartment': 'ქუჩა, კორპუსი, ბინა',
    'Write your city': 'მიუთითეთ ქალაქი',
    'Choose how to pay': 'აირჩიეთ გადახდის მეთოდი',
    'Pay the courier when the order arrives': 'გადაუხდით კურიერს, როცა შეკვეთა მოვა',
    'The shop sends the bank details in the chat': 'მაღაზია ჩატში გამოგიგზავნით საბანკო რეკვიზიტებს',
    'The shop sends a payment link in the chat': 'მაღაზია ჩატში გამოგიგზავნით გადახდის ბმულს',
    'Pay in cash': 'ნაღდი ფულით გადახდა',
    'Nothing matches': 'ვერაფერი მოიძებნა',
    Shop: 'მაღაზია',
    Saved: 'შენახული',
    Bag: 'კალათა',
    'Bag (:count)': 'კალათა (:count)',
    Categories: 'კატეგორიები',
    Breadcrumbs: 'ნავიგაცია',
    'Skip to content': 'მთავარ შიგთავსზე გადასვლა',
    'Page not found': 'გვერდი ვერ მოიძებნა',
    'The link may be old. Everything the shop has is one tap away.': 'შესაძლოა ბმული ძველია. მაღაზიის ყველა ნივთი ერთი შეხებითაა.',
    'Shop now': 'პროდუქცია',
    'On sale': 'ფასდაკლებით',
    'Shop by category': 'კატეგორიები',
    'Sort and filter': 'დალაგება და ფილტრი',
    'See all': 'ყველას ნახვა',
    'All categories (:count)': 'ყველა კატეგორია (:count)',
    'All (:count)': 'ყველა (:count)',
    'Show less': 'ნაკლების ჩვენება',
    'Find a category': 'კატეგორიის ძებნა',
    'No category with that name.': 'ასეთი კატეგორია ვერ მოიძებნა.',
    'See all :count': 'ყველას ნახვა (:count)',
    'See all :count products': 'ყველა :count ნივთის ნახვა',
    'About us': 'ჩვენ შესახებ',
    Pictured: 'ფოტოზე',
    ':count categories': ':count კატეგორია',
    'Prices from': 'ფასი იწყება',
    Featured: 'გამორჩეული',
    'Show :name': 'ჩვენება: :name',
    Bestseller: 'ბესტსელერი',
    'Just in': 'ახალი შემოსვლა',
    'View product': 'ნახვა',
    'Easy ordering': 'მარტივი შეკვეთა',
    'Add to bag and send the order in a chat': 'დაამატეთ კალათაში და გამოგვიგზავნეთ შეკვეთა ჩატში',
    'How ordering works': 'როგორ ხდება შეკვეთა',
    'Results for “:query”': 'ძებნა: „:query“',
    'Try fewer filters, or another word.': 'სცადეთ ნაკლები ფილტრი ან სხვა სიტყვა.',
    'Show all products': 'ყველა ნივთის ჩვენება',
    'Clear search': 'ძებნის გასუფთავება',
    Remove: 'წაშლა',
    'Nothing found for “:query”.': '„:query“ ვერ მოიძებნა.',
    'Add to bag': 'კალათაში დამატება',
    Added: 'დაემატა',
    'Added to bag': 'დაემატა კალათაში',
    'View bag': 'კალათის ნახვა',
    Quantity: 'რაოდენობა',
    Fewer: 'ნაკლები',
    More: 'მეტი',
    'In stock': 'მარაგშია',
    Was: 'იყო',
    'Open photo': 'ფოტოს გახსნა',
    Photos: 'ფოტოები',
    'Photo :number': 'ფოტო :number',
    'About this item': 'ნივთის შესახებ',
    'Message copied. Paste it in the chat, so we know which item you want.': 'შეტყობინება დაკოპირდა. ჩასვით ჩატში, რომ ვიცოდეთ, რომელი ნივთი გსურთ.',
    'Or order this item right away in a chat:': 'ან შეუკვეთეთ ეს ნივთი პირდაპირ ჩატში:',
    'Ask us when it is back:': 'გვკითხეთ, როდის დაბრუნდება:',
    'Order on :app': 'შეკვეთა: :app',
    'Ask on :app': 'კითხვა: :app',
    'Recently viewed': 'ბოლოს ნანახი',
    'Save for later': 'შენახვა',
    'Remove from saved': 'შენახულიდან წაშლა',
    'Saved for later': 'შეინახა',
    'Removed from saved': 'წაიშალა შენახულიდან',
    'Nothing saved yet': 'ჯერ არაფერი შეგინახავთ',
    'Tap the heart on an item to keep it here for later.': 'დააჭირეთ გულს ნივთზე და ის აქ შეინახება.',
    'Start shopping': 'პროდუქციის ნახვა',
    'Your bag is empty': 'კალათა ცარიელია',
    'Add items you like, then send the order in a chat.': 'დაამატეთ მოწონებული ნივთები, შემდეგ გამოგვიგზავნეთ შეკვეთა ჩატში.',
    'An item that is no longer in the shop': 'ნივთი, რომელიც მაღაზიაში აღარ არის',
    'Sold out in this choice': 'ეს ვარიანტი ამოიწურა',
    Items: 'ნივთები',
    Total: 'სულ',
    'Agreed in the chat': 'შეთანხმდებით ჩატში',
    'Depends on the city': 'დამოკიდებულია ქალაქზე',
    'elsewhere :amount': 'სხვაგან :amount',
    'Delivery day and time': 'მიწოდების დღე და დრო',
    'Delivery time': 'მიწოდების დრო',
    Day: 'დღე',
    Time: 'დრო',
    Today: 'დღეს',
    Tomorrow: 'ხვალ',
    'Choose the delivery day and time': 'აირჩიეთ მიწოდების დღე და დრო',
    'Questions and answers': 'კითხვები და პასუხები',
    Appearance: 'გარეგნობა',
    Light: 'ღია',
    Dark: 'მუქი',
    'Switch to light mode': 'ღია რეჟიმზე გადართვა',
    'Switch to dark mode': 'მუქ რეჟიმზე გადართვა',
    Previous: 'წინა',
    Next: 'შემდეგი',
    Checkout: 'შეკვეთის გაფორმება',
    'No payment on the website: you agree on it with the shop in the chat.': 'საიტზე გადახდა არ ხდება: გადახდაზე მაღაზიას ჩატში შეუთანხმდებით.',
    'Delivery details': 'მიწოდების დეტალები',
    'Back to bag': 'კალათაში დაბრუნება',
    Name: 'სახელი',
    Phone: 'ტელეფონი',
    Address: 'მისამართი',
    Note: 'შენიშვნა',
    'Delivery address': 'მიწოდების მისამართი',
    'City, street, building, apartment': 'ქალაქი, ქუჩა, კორპუსი, ბინა',
    'Note (optional)': 'შენიშვნა (არასავალდებულო)',
    'e.g. a good time to deliver': 'მაგ. მოსახერხებელი დრო მიწოდებისთვის',
    'Kept on this device only, for your next order.': 'ინახება მხოლოდ ამ მოწყობილობაზე, შემდეგი შეკვეთისთვის.',
    'Write your name': 'მიუთითეთ სახელი',
    'Write a phone number we can call': 'მიუთითეთ ტელეფონის ნომერი',
    'Write where to deliver': 'მიუთითეთ მიწოდების მისამართი',
    'Send on Instagram': 'გაგზავნა Instagram-ზე',
    'Send on Messenger': 'გაგზავნა Messenger-ში',
    'Send on WhatsApp': 'გაგზავნა WhatsApp-ში',
    'Copy the order': 'შეკვეთის კოპირება',
    'Almost done': 'თითქმის მზადაა',
    'Your order is copied': 'შეკვეთა დაკოპირდა',
    'Paste it in the Instagram chat that opened and send it. The shop confirms the order and payment there.': 'ჩასვით გახსნილ Instagram ჩატში და გაგზავნეთ. მაღაზია იქვე დაგიდასტურებთ შეკვეთას და გადახდას.',
    'Send the message in the chat that opened (paste it if it is empty). The shop confirms the order and payment there.': 'გაგზავნეთ შეტყობინება გახსნილ ჩატში (თუ ცარიელია, ჩასვით). მაღაზია იქვე დაგიდასტურებთ შეკვეთას და გადახდას.',
    'Send it to the shop in any chat. The shop confirms the order and payment there.': 'გაუგზავნეთ მაღაზიას ნებისმიერ ჩატში. მაღაზია იქვე დაგიდასტურებთ შეკვეთას და გადახდას.',
    Copied: 'დაკოპირდა',
    'Copy again': 'ხელახლა კოპირება',
    'Open the chat again': 'ჩატის ხელახლა გახსნა',
    'Done, empty the bag': 'მზადაა, კალათის გასუფთავება',
    'Size advisor': 'ზომის მრჩეველი',
    'Find my size': 'ჩემი ზომის პოვნა',
    'Size chart': 'ზომების ცხრილი',
    'Your size': 'თქვენი ზომა',
    'Your size is :size': 'თქვენი ზომაა :size',
    "Let's find your fit": 'ვიპოვოთ თქვენი ზომა',
    'Two measurements are all it takes. Drag to adjust.': 'ორი მონაცემი საკმარისია. გადაადგილეთ სლაიდერი.',
    'Whose sizes': 'ვისი ზომები',
    Women: 'ქალი',
    Men: 'კაცი',
    Height: 'სიმაღლე',
    Weight: 'წონა',
    cm: 'სმ',
    'ft/in': 'ფტ/დმ',
    ft: 'ფტ',
    in: 'დმ',
    kg: 'კგ',
    lb: 'ფუნტი',
    Units: 'ერთეულები',
    'Live estimate': 'სავარაუდო ზომა',
    'Refined in the next steps': 'დაზუსტდება შემდეგ ნაბიჯებში',
    'Saved privately on this device, so every item shows your size': 'ინახება მხოლოდ ამ მოწყობილობაზე, რომ ყველა ნივთზე თქვენი ზომა გამოჩნდეს',
    'Step :step of 3': 'ნაბიჯი :step, სულ 3',
    Continue: 'გაგრძელება',
    'See my size': 'ჩემი ზომის ნახვა',
    Change: 'შეცვლა',
    'Choose size :size': 'ზომა :size-ის არჩევა',
    'Your shape': 'თქვენი აღნაგობა',
    'Clothes fit bodies, not numbers. Not sure? Leave it at average.': 'ტანსაცმელი სხეულს ერგება და არა ციფრებს. თუ არ ხართ დარწმუნებული, დატოვეთ საშუალო.',
    Bust: 'მკერდი',
    Chest: 'გულმკერდი',
    'Chest and shoulders': 'მკერდი და მხრები',
    'Hips and thighs': 'თეძო და ბარძაყი',
    Muscular: 'დაკუნთული',
    Stomach: 'მუცელი',
    Hips: 'თეძო',
    Waist: 'წელი',
    Slimmer: 'ვიწრო',
    Average: 'საშუალო',
    Broader: 'განიერი',
    Flatter: 'ბრტყელი',
    Rounder: 'მომრგვალო',
    Narrower: 'ვიწრო',
    Fuller: 'სავსე',
    'How do you like it to fit?': 'როგორი მორგება გიყვართ?',
    'We will size around the way you wear it.': 'ზომას თქვენს სტილს მოვარგებთ.',
    fit_label: 'მორგება',
    fit_close: 'ტანზე მომდგარი',
    'Follows the body. Sharp and tailored.': 'მიჰყვება სხეულს, გამოკვეთილი ფორმით.',
    'As designed': 'როგორც ჩაფიქრებულია',
    'The silhouette the designer intended.': 'სილუეტი, რომელიც დიზაინერმა ჩაიფიქრა.',
    Relaxed: 'თავისუფალი',
    'Room to move and layer underneath.': 'მეტი თავისუფლება და ადგილი ქვედა ფენისთვის.',
    'Your measurements are outside our size chart. Write to us and we will help.': 'თქვენი ზომები ჩვენს ცხრილს სცდება. მოგვწერეთ და დაგეხმარებით.',
    'This item does not come in your size. The closest is :size, and it will sit tighter than you want.': 'ეს ნივთი თქვენს ზომაში არ არის. ყველაზე ახლოს არის :size, მაგრამ სასურველზე ვიწრო იქნება.',
    'This item does not come in your size. The closest is :size, and it will sit looser than you want.': 'ეს ნივთი თქვენს ზომაში არ არის. ყველაზე ახლოს არის :size, მაგრამ სასურველზე განიერი იქნება.',
    'Your size is :size, not in this item': 'თქვენი ზომაა :size, ამ ნივთში არ არის',
    'This size is sold out right now.': 'ეს ზომა ამჟამად ამოწურულია.',
    'You are close to :size: take it if you want more room.': 'ახლოს ხართ ზომასთან :size. აირჩიეთ, თუ მეტი თავისუფლება გსურთ.',
    'You are close to :size: take it if you want it closer to the body.': 'ახლოს ხართ ზომასთან :size. აირჩიეთ, თუ უფრო მომდგარი გსურთ.',
    'It should sit the way you like it.': 'უნდა მოგერგოთ ისე, როგორც გიყვართ.',
    'An estimate from your answers and standard European sizes. This item may run a little larger or smaller.': 'გამოთვლილია თქვენი პასუხებითა და სტანდარტული ევროპული ზომებით. ეს ნივთი შეიძლება ოდნავ დიდი ან პატარა იყოს.',
    'Body measurements by standard European sizes. This item may run a little larger or smaller.': 'სხეულის ზომები სტანდარტული ევროპული ცხრილით. ეს ნივთი შეიძლება ოდნავ დიდი ან პატარა იყოს.',
    'Delete my measurements': 'ჩემი ზომების წაშლა',
    'Upper garment measurements': 'ზედა ტანსაცმლის ზომები',
    'Lower garment measurements': 'ქვედა ტანსაცმლის ზომები',
    Size: 'ზომა',
};

/** English for the few keys that are codes rather than words (payment methods arrive as their stored values). */
const EN: Record<string, string> = {
    cod: 'Cash on delivery',
    bank_transfer: 'Bank transfer',
    prepaid_link: 'Card, by a payment link',
    cash: 'Cash',
    fit_close: 'Close',
    fit_label: 'Fit',
};

export const LangContext = createContext<Lang>('ka');

export function translate(lang: Lang, key: string, replacements: Record<string, string | number> = {}): string {
    let text = lang === 'ka' ? (KA[key] ?? key) : (EN[key] ?? key);

    for (const [name, value] of Object.entries(replacements)) {
        text = text.replaceAll(`:${name}`, String(value));
    }

    return text;
}

export function useT() {
    const lang = useContext(LangContext);

    return useCallback((key: string, replacements?: Record<string, string | number>) => translate(lang, key, replacements), [lang]);
}

/** A payment method by the name the shop's platform gives it, in the buyer's language. */
export function paymentName(labels: Record<string, { ka: string; en: string }> | undefined, method: string, lang: Lang): string {
    return labels?.[method]?.[lang] ?? translate(lang, method);
}

export function usePaymentName(labels: Record<string, { ka: string; en: string }> | undefined) {
    const lang = useContext(LangContext);

    return useCallback((method: string) => paymentName(labels, method, lang), [labels, lang]);
}

let storeCurrency = 'GEL';

const SYMBOLS: Record<string, string> = { GEL: '₾', USD: '$', EUR: '€' };

/** The shop's currency code from the catalog; set once before the site draws. */
export function setStoreCurrency(currency: string | undefined): void {
    storeCurrency = currency !== undefined && currency in SYMBOLS ? currency : 'GEL';
}

/** "₾", "$" or "€". */
export function storeCurrencySymbol(): string {
    return SYMBOLS[storeCurrency];
}

/** Minor units in the shop's currency: "69 ₾", "29.90 ₾"; "$69", "$29.90" for dollars and euros. */
export function money(minor: number): string {
    const units = minor / 100;
    const text = Number.isInteger(units) ? String(units) : units.toFixed(2);

    if (storeCurrency === 'GEL') {
        return `${text} ${SYMBOLS.GEL}`;
    }

    const [whole, decimals] = text.split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return `${SYMBOLS[storeCurrency]}${grouped}${decimals ? `.${decimals}` : ''}`;
}
