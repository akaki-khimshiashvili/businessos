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
};

export const LangContext = createContext<Lang>('ka');

export function translate(lang: Lang, key: string, replacements: Record<string, string | number> = {}): string {
    let text = lang === 'ka' ? (KA[key] ?? key) : key;

    for (const [name, value] of Object.entries(replacements)) {
        text = text.replaceAll(`:${name}`, String(value));
    }

    return text;
}

export function useT() {
    const lang = useContext(LangContext);

    return useCallback((key: string, replacements?: Record<string, string | number>) => translate(lang, key, replacements), [lang]);
}

/** Tetri as lari: "69 ₾", "29.90 ₾". */
export function money(tetri: number): string {
    const lari = tetri / 100;

    return `${Number.isInteger(lari) ? lari : lari.toFixed(2)} ₾`;
}
