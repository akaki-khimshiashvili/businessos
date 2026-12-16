import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'products',
    title: { en: 'Products and stock', ka: 'პროდუქტები და მარაგი' },
    summary: { en: 'Sizes and colors, photos, import, Shopify', ka: 'ზომები და ფერები, ფოტოები, შემოტანა, Shopify' },
    articles: [
        {
            id: 'add',
            q: { en: 'How do I add a product with sizes and colors?', ka: 'როგორ დავამატო პროდუქტი ზომებითა და ფერებით?' },
            a: { en: 'Each size and color pair is a variant with its own stock. Up to 100 variants per product.', ka: 'ზომისა და ფერის ყოველი წყვილი ცალკე ვარიანტია საკუთარი მარაგით. ერთ პროდუქტს მაქსიმუმ 100 ვარიანტი აქვს.' },
            steps: {
                en: ['Open {Products} and press {Add}.', 'Fill in {Product name} and {Selling price}; add {Cost price} to see profit.', 'Add a photo.', 'Press {Add variant} for each size and color, and type the stock of each.', 'Press {Save}.'],
                ka: ['გახსენით {Products} და დააჭირეთ {Add}.', 'შეავსეთ {Product name} და {Selling price}; მოგების სანახავად დაამატეთ {Cost price}.', 'დაამატეთ ფოტო.', 'თითო ზომისა და ფერისთვის დააჭირეთ {Add variant} და ჩაწერეთ მარაგი.', 'დააჭირეთ {Save}.'],
            },
            link: { route: 'products.create', label: 'Add product' },
        },
        {
            id: 'update-stock',
            q: { en: 'New goods arrived. How do I update stock?', ka: 'ახალი საქონელი მოვიდა. როგორ განვაახლო მარაგი?' },
            a: { en: 'Change the number for each size or color. Buyers who asked for a sold-out one appear in the restock list.', ka: 'შეცვალეთ რაოდენობა თითო ზომასა და ფერზე. ვინც გაყიდულს ითხოვდა, მარაგის მომლოდინეთა სიაში გამოჩნდება.' },
            steps: { en: ['Open {Products} and tap the product.', 'Type the new stock next to each variant.', 'Press {Save}.'], ka: ['გახსენით {Products} და აირჩიეთ პროდუქტი.', 'ყოველ ვარიანტთან ჩაწერეთ ახალი რაოდენობა.', 'დააჭირეთ {Save}.'] },
            link: { route: 'products.index', label: 'Products' },
        },
        {
            id: 'sold-out',
            q: { en: 'How do I see which sizes are sold out or running low?', ka: 'როგორ ვნახო, რომელი ზომა გაიყიდა ან მთავრდება?' },
            a: { en: 'On the products list each size shows its count: red and crossed out means sold out, amber means 3 or fewer. The two tiles at the top list products with any such size.', ka: 'პროდუქტების სიაში ყოველ ზომას თავისი რაოდენობა აწერია: წითელი და გადახაზული ნიშნავს, რომ გაიყიდა, ქარვისფერი კი 3 ან ნაკლებს. ზემოთ ორი ფილა აჩვენებს პროდუქტებს, რომლებშიც ასეთი ზომა არის.' },
            steps: { en: ['Open {Products}.', 'Tap {Running low} or {Out of stock}.', 'Tap the tile again to see everything.'], ka: ['გახსენით {Products}.', 'აირჩიეთ {Running low} ან {Out of stock}.', 'ყველას სანახავად ფილას ხელახლა დააჭირეთ.'] },
            link: { route: 'products.index', label: 'Products' },
        },
        {
            id: 'photos',
            q: { en: 'A photo will not upload.', ka: 'ფოტო არ იტვირთება.' },
            a: { en: 'Product photos must be JPG, PNG or WebP, up to 4 MB. There is one main photo and up to 8 more.', ka: 'პროდუქტის ფოტო უნდა იყოს JPG, PNG ან WebP, 4 MB-მდე. არის ერთი მთავარი და მაქსიმუმ 8 დამატებითი ფოტო.' },
            steps: { en: ['If the photo is from an iPhone in HEIC format, save it as JPG (or take a screenshot of it).', 'If it is larger than 4 MB, send it to yourself in a smaller size.', 'Upload it again.'], ka: ['თუ iPhone-ის ფოტო HEIC ფორმატშია, შეინახეთ JPG-ად (ან გადაუღეთ სქრინშოტი).', 'თუ 4 MB-ზე დიდია, შეამცირეთ ზომა.', 'ატვირთეთ თავიდან.'] },
        },
        {
            id: 'hide-delete',
            q: { en: 'How do I hide or delete a product?', ka: 'როგორ დავმალო ან წავშალო პროდუქტი?' },
            a: { en: 'Hiding keeps it for later and takes it off sale. Deleting removes it for good.', ka: 'დამალვა ინახავს პროდუქტს და გაყიდვიდან ხსნის. წაშლა საბოლოოა.' },
            steps: { en: ['Open the product.', 'To hide, switch off {Available for orders} and {Save}.', 'To delete, press {Delete product} and confirm.'], ka: ['გახსენით პროდუქტი.', 'დასამალად გათიშეთ {Available for orders} და {Save}.', 'წასაშლელად დააჭირეთ {Delete product} და დაადასტურეთ.'] },
        },
        {
            id: 'limit',
            q: { en: 'How many products can I have for sale? Why was one saved hidden?', ka: 'რამდენი პროდუქტი შემიძლია მქონდეს გასაყიდად? რატომ შეინახა დამალულად?' },
            a: { en: 'Your plan sets how many products can be for sale at once: Starter 60, Business 150, Pro 350; the free trial has Business’s. Hidden products do not count. Imports and Shopify sync save the ones over the limit as hidden (Shopify itself is not changed). A smaller plan hides nothing, it only stops you adding more.', ka: 'ერთდროულად გასაყიდი პროდუქტების რაოდენობას გეგმა განსაზღვრავს: Starter 60, Business 150, Pro 350; უფასო საცდელ პერიოდში Business-ის რაოდენობაა. დამალული პროდუქტები არ ითვლება. იმპორტი და Shopify-სთან სინქრონიზაცია ლიმიტს ზემოთ პროდუქტებს დამალულად ინახავს (თვითონ Shopify-ში არაფერი იცვლება). უფრო მცირე გეგმა არაფერს მალავს, მხოლოდ ახლის დამატებას აჩერებს.' },
            steps: { en: ['Open {Products} to see how many are for sale.', 'Hide one you no longer sell, then switch the other on.', 'Or open {Plan} for a bigger plan.'], ka: ['გახსენით {Products} და ნახეთ, რამდენია გასაყიდად.', 'დამალეთ ის, რასაც აღარ ყიდით, შემდეგ ჩართეთ სხვა.', 'ან უფრო დიდი პაკეტისთვის გახსენით {Plan}.'] },
            link: { route: 'products.index', label: 'Products' },
        },
        {
            id: 'import',
            q: { en: 'How do I import products from Excel?', ka: 'როგორ შემოვიტანო პროდუქტები Excel-იდან?' },
            a: { en: 'Excel (.xlsx), .ods or .csv up to 10 MB, with a header row. New products are added, existing ones updated, empty cells change nothing and nothing is deleted.', ka: 'Excel (.xlsx), .ods ან .csv, 10 MB-მდე, სათაურების მწკრივით. ახალი პროდუქტები ემატება, არსებული ახლდება, ცარიელი უჯრა არაფერს ცვლის და არაფერი იშლება.' },
            steps: { en: ['Open {Products} and press {Import}.', 'Use {Download a template} if you do not have a file.', 'Press {Choose a file}.', 'Check which column is which (the name column is required), then start the import.'], ka: ['გახსენით {Products} და დააჭირეთ {Import}.', 'თუ ფაილი არ გაქვთ, გამოიყენეთ {Download a template}.', 'დააჭირეთ {Choose a file}.', 'შეამოწმეთ, რომელი სვეტი რას ნიშნავს (სახელის სვეტი სავალდებულოა) და დაიწყეთ შემოტანა.'] },
            link: { route: 'products.import.create', label: 'Import' },
        },
        {
            id: 'import-errors',
            q: { en: 'The import says the file cannot be read.', ka: 'შემოტანა ამბობს, რომ ფაილი ვერ წაიკითხა.' },
            a: { en: 'The file needs a header row and products under it.', ka: 'ფაილს სჭირდება სათაურების მწკრივი და მის ქვეშ პროდუქტები.' },
            steps: { en: ['Save the file again as .xlsx or .csv.', 'Make sure the first row has column names and there are no merged cells above it.', 'Upload it again.'], ka: ['შეინახეთ ფაილი თავიდან .xlsx ან .csv ფორმატით.', 'დარწმუნდით, რომ პირველ მწკრივში სვეტების სახელებია და ზემოთ გაერთიანებული უჯრები არ არის.', 'ატვირთეთ თავიდან.'] },
        },
        {
            id: 'from-posts',
            q: { en: 'Can I make products from my Instagram or Facebook posts?', ka: 'შეიძლება Instagram-ის ან Facebook-ის პოსტებიდან პროდუქტების შექმნა?' },
            a: { en: 'Yes. The AI reads up to 50 posts and suggests products; you choose which to add. Nothing changes on your account. An account must be connected.', ka: 'დიახ. AI კითხულობს 50-მდე პოსტს და გთავაზობთ პროდუქტებს; თქვენ ირჩევთ, რომელი დაემატოს. თქვენს ანგარიშზე არაფერი იცვლება. ანგარიში დაკავშირებული უნდა იყოს.' },
            steps: { en: ['Open {Products} and press {From your posts}.', 'Read your latest posts or choose some.', 'Check prices, sizes and stock of each suggestion.', 'Add the ones you want.'], ka: ['გახსენით {Products} და დააჭირეთ {From your posts}.', 'წააკითხეთ ბოლო პოსტები ან აირჩიეთ სასურველი.', 'გადაამოწმეთ თითო შემოთავაზების ფასი, ზომები და მარაგი.', 'დაამატეთ, რომელიც გინდათ.'] },
            link: { route: 'products.from-posts.create', label: 'From your posts' },
        },
        {
            id: 'categories',
            q: { en: 'How do I make categories?', ka: 'როგორ შევქმნა კატეგორიები?' },
            a: { en: 'Categories group products on your website so buyers find things faster.', ka: 'კატეგორიები საიტზე პროდუქტებს აჯგუფებს, რომ მყიდველმა მალე იპოვოს.' },
            steps: { en: ['Open {Products}, then {Categories} (or {Make categories}).', 'Create a category and choose its products.', 'You can also set the category on a single product in {Category}.'], ka: ['გახსენით {Products}, შემდეგ {Categories} (ან {Make categories}).', 'შექმენით კატეგორია და აირჩიეთ პროდუქტები.', 'ცალკეულ პროდუქტზე კატეგორია ველში {Category} ითითება.'] },
            link: { route: 'products.categories.index', label: 'Categories' },
        },
        {
            id: 'english-names',
            q: { en: 'How do products get English names?', ka: 'საიდან ჩნდება პროდუქტების ინგლისური სახელები?' },
            a: { en: 'The AI translates names and categories for the English version of your website and English chats. You can change any of them.', ka: 'AI თარგმნის სახელებსა და კატეგორიებს საიტის ინგლისური ვერსიისა და ინგლისურენოვანი ჩატებისთვის. ნებისმიერის შეცვლა შეგიძლიათ.' },
            steps: { en: ['Open {Products}.', 'If some have no English name, press {Translate all}.', 'To correct one, open the product and edit its English name.'], ka: ['გახსენით {Products}.', 'თუ ზოგს ინგლისური სახელი არ აქვს, დააჭირეთ {Translate all}.', 'შესასწორებლად გახსენით პროდუქტი და შეცვალეთ ინგლისური სახელი.'] },
            link: { route: 'products.index', label: 'Products' },
        },
        {
            id: 'shopify',
            q: { en: 'I sell on Shopify. Can I connect my store?', ka: 'Shopify-ზე ვყიდი. შეიძლება მაღაზიის დაკავშირება?' },
            a: { en: 'Yes. Products and stock then update both ways. Your Shopify store becomes your website, so the BusinessOS website goes offline.', ka: 'დიახ. პროდუქტები და მარაგი ორივე მხარეს ახლდება. საიტად თქვენი Shopify მაღაზია ითვლება, ამიტომ BusinessOS-ის საიტი ითიშება.' },
            steps: { en: ['In Shopify admin, find your address ending in myshopify.com (Settings → Domains).', 'Open {Connected accounts} and find {Shopify store}.', 'Type the {Store address} and connect.', 'Use {Sync with Shopify} on the products page to refresh at once.'], ka: ['Shopify-ის ადმინში იპოვეთ მისამართი, რომელიც myshopify.com-ით მთავრდება (Settings → Domains).', 'გახსენით {Connected accounts} და იპოვეთ {Shopify store}.', 'ჩაწერეთ {Store address} და დააკავშირეთ.', 'დაუყოვნებლივ განსაახლებლად პროდუქტების გვერდზე დააჭირეთ {Sync with Shopify}.'] },
            link: { route: 'settings.channels', label: 'Connected accounts', can: 'manageShop' },
        },
        {
            id: 'analytics',
            q: { en: 'Which products sell best, and which do not sell?', ka: 'რომელი პროდუქტი იყიდება ყველაზე კარგად და რომელი საერთოდ არა?' },
            a: { en: 'Product analytics shows best sellers, items not sold in 30 days and items with much interest but few sales.', ka: 'პროდუქტების ანალიტიკა აჩვენებს ბესტსელერებს, 30 დღის განმავლობაში გაუყიდავს და ისეთს, რომლითაც ბევრი ინტერესდება, მაგრამ ცოტა ყიდულობს.' },
            steps: { en: ['Open {Products}, then {Analytics}.', 'Choose {30 days}, {90 days} or {12 months}.'], ka: ['გახსენით {Products}, შემდეგ {Analytics}.', 'აირჩიეთ {30 days}, {90 days} ან {12 months}.'] },
            link: { route: 'products.analytics', label: 'Analytics' },
        },
    ],
};

export default section;
