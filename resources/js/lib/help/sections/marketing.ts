import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'marketing',
    title: { en: 'Posts, promotions and ads', ka: 'პოსტები, ფასდაკლებები და რეკლამა' },
    summary: { en: 'Publishing, scheduling, discounts, ad advice', ka: 'გამოქვეყნება, დაგეგმვა, ფასდაკლება, რეკლამის რჩევები' },
    articles: [
        {
            id: 'post',
            q: { en: 'How do I publish a post to Instagram and Facebook?', ka: 'როგორ გამოვაქვეყნო პოსტი Instagram-სა და Facebook-ზე?' },
            a: { en: 'Up to 10 photos (JPG, PNG or WebP, 8 MB each; the first is the cover), a caption up to 2,200 characters and at most 5 hashtags.', ka: '10-მდე ფოტო (JPG, PNG ან WebP, თითო 8 MB-მდე; პირველი გარეკანია), ტექსტი 2200 სიმბოლომდე და მაქსიმუმ 5 ჰეშთეგი.' },
            steps: { en: ['Open {Marketing}, then {Posts}, and press {New post}.', 'Press {Add photos}.', 'Under each photo, choose the products on it.', 'Write the caption. The {Translate} tab puts it into another language.', 'Choose the accounts.', 'Press {Publish now}.'], ka: ['გახსენით {Marketing}, შემდეგ {Posts} და დააჭირეთ {New post}.', 'დააჭირეთ {Add photos}.', 'თითოეული ფოტოს ქვეშ მონიშნეთ, რომელი პროდუქტებია მასზე.', 'დაწერეთ ტექსტი. ჩანართი {Translate} მას სხვა ენაზე თარგმნის.', 'აირჩიეთ ანგარიშები.', 'დააჭირეთ {Publish now}.'] },
            link: { route: 'posts.create', label: 'New post' },
        },
        {
            id: 'schedule',
            q: { en: 'Can I schedule a post for later?', ka: 'შეიძლება პოსტის მომავალში დაგეგმვა?' },
            a: { en: 'Yes, from 5 minutes to 60 days ahead, in Tbilisi time.', ka: 'დიახ, 5 წუთიდან 60 დღემდე წინ, თბილისის დროით.' },
            steps: { en: ['Make the post.', 'Choose {Later} and set {Date and time (Tbilisi)}.', 'Press {Schedule}.'], ka: ['შექმენით პოსტი.', 'აირჩიეთ {Later} და მიუთითეთ {Date and time (Tbilisi)}.', 'დააჭირეთ {Schedule}.'] },
            link: { route: 'posts.create', label: 'New post' },
        },
        {
            id: 'post-failed',
            q: { en: 'A post says “Not published”.', ka: 'პოსტს აწერია „არ გამოქვეყნდა“.' },
            a: { en: 'The usual reasons are an expired login, a disconnected account or Meta not answering. The post shows which.', ka: 'ხშირი მიზეზებია ვადაგასული შესვლა, გათიშული ანგარიში ან Meta-ს უპასუხობა. პოსტზე მიზეზი წერია.' },
            steps: { en: ['Open {Posts} and read the message on the post.', 'If it mentions the login, reconnect in {Connected accounts}.', 'Press {Try again}.'], ka: ['გახსენით {Posts} და წაიკითხეთ პოსტზე მითითებული მიზეზი.', 'თუ შესვლას ეხება, თავიდან დააკავშირეთ გვერდზე {Connected accounts}.', 'დააჭირეთ {Try again}.'] },
            link: { route: 'posts.index', label: 'Posts' },
        },
        {
            id: 'sale',
            q: { en: 'How do I make a discount or promotion?', ka: 'როგორ გავაკეთო ფასდაკლება ან აქცია?' },
            a: { en: 'Choose a kind of sale (percent off, amount off, set price, bundle, second one half price, gift and more) and the products it covers. The AI assistant then quotes the new prices.', ka: 'აირჩიეთ აქციის ტიპი (პროცენტი, თანხა, ფიქსირებული ფასი, კომპლექტი, მეორე ნახევარ ფასად, საჩუქარი და სხვა) და პროდუქტები. AI ასისტენტი ახალ ფასებს ასახელებს.' },
            steps: { en: ['Open {Marketing}, then {Sales}, and press {New sale}.', 'Choose the {Kind of sale} and give it a {Name}.', 'Set {First day} and {Last day}, or leave them empty.', 'Choose {All products} or pick products.', 'Press {Save sale}.'], ka: ['გახსენით {Marketing}, შემდეგ {Sales} და დააჭირეთ {New sale}.', 'აირჩიეთ {Kind of sale} და მიუთითეთ {Name}.', 'მიუთითეთ {First day} და {Last day}, ან დატოვეთ ცარიელი.', 'აირჩიეთ {All products} ან კონკრეტული პროდუქტები.', 'დააჭირეთ {Save sale}.'] },
            link: { route: 'sales.create', label: 'New sale' },
        },
        {
            id: 'stop-sale',
            q: { en: 'How do I stop a sale?', ka: 'როგორ შევაჩერო აქცია?' },
            a: { en: 'Pause it to use it again later, or delete it. Prices go back to normal.', ka: 'შეაჩერეთ, თუ მოგვიანებით დაგჭირდებათ, ან წაშალეთ. ფასები ჩვეულებრივს დაუბრუნდება.' },
            steps: { en: ['Open {Sales}.', 'Press {Pause}, or open the sale and press {Delete sale}.'], ka: ['გახსენით {Sales}.', 'დააჭირეთ {Pause}, ან გახსენით აქცია და დააჭირეთ {Delete sale}.'] },
            link: { route: 'sales.index', label: 'Sales' },
        },
        {
            id: 'ads',
            q: { en: 'How do I see my Facebook and Instagram ads here?', ka: 'როგორ ვნახო აქ ჩემი Facebook-ისა და Instagram-ის რეკლამები?' },
            a: { en: 'Connect the Meta ad account. Log in with the Facebook profile that runs the shop’s ads and leave every permission on.', ka: 'დააკავშირეთ Meta-ს სარეკლამო ანგარიში. შედით იმ Facebook პროფილით, რომელიც მაღაზიის რეკლამას მართავს, და ყველა ნებართვა ჩართული დატოვეთ.' },
            steps: { en: ['Open {Marketing}, then {Ads}.', 'Press {Connect Meta ads}.', 'Choose the shop’s ad account. Numbers appear in about a minute.'], ka: ['გახსენით {Marketing}, შემდეგ {Ads}.', 'დააჭირეთ {Connect Meta ads}.', 'აირჩიეთ მაღაზიის სარეკლამო ანგარიში. მონაცემები დაახლოებით ერთ წუთში გამოჩნდება.'] },
            link: { route: 'marketing.ads', label: 'Ads' },
        },
        {
            id: 'advice',
            q: { en: 'What is the AI ads advice and why can I not get more?', ka: 'რა არის AI-ს სარეკლამო რჩევა და რატომ ვეღარ ვიღებ ახალს?' },
            a: { en: 'The AI reads your sales, chats, posts and ads and writes what to do next. Each plan allows a number per month (Lite and Starter 1, Business 4, Pro 8); new ones come on the 1st.', ka: 'AI კითხულობს გაყიდვებს, ჩატებს, პოსტებსა და რეკლამას და წერს, რა გააკეთოთ. ყოველ გეგმას თვიური რაოდენობა აქვს (Lite და Starter 1, Business 4, Pro 8); ახალი ყოველი თვის 1-ში.' },
            steps: { en: ['Open {Ads}.', 'Set {Your goal} and budget so the advice fits.', 'Press {Get advice}.'], ka: ['გახსენით {Ads}.', 'მიუთითეთ {Your goal} და ბიუჯეტი, რომ რჩევა მოერგოს.', 'დააჭირეთ {Get advice}.'] },
            link: { route: 'marketing.ads', label: 'Ads' },
        },
    ],
};

export default section;
