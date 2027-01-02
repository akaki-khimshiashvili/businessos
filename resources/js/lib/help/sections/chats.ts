import type { HelpSection } from '../types';

const section: HelpSection = {
    slug: 'chats',
    title: { en: 'Chats and the AI assistant', ka: 'ჩატები და AI ასისტენტი' },
    summary: { en: 'When the AI answers, taking over, blocking, replying', ka: 'როდის პასუხობს AI, ჩატის აღება, დაბლოკვა, პასუხი' },
    articles: [
        {
            id: 'turn-on',
            q: { en: 'How do I turn the AI assistant on or off?', ka: 'როგორ ჩავრთო ან გავთიშო AI ასისტენტი?' },
            a: { en: 'It is one switch. It answers prices, sizes, stock and delivery from your products, and asks buyers for what an order needs. When off, your team answers everything and the AI still sorts chats. In an online shop the same switch also turns comment replies and reminders to quiet buyers on or off.', ka: 'ეს ერთი გადამრთველია. ასისტენტი თქვენი პროდუქტების მიხედვით პასუხობს ფასს, ზომას, მარაგსა და მიწოდებაზე და მყიდველს სთხოვს შეკვეთისთვის საჭირო მონაცემებს. გათიშულზე ყველაფერს თქვენი გუნდი პასუხობს, AI კი მაინც ახარისხებს ჩატებს. ონლაინ მაღაზიაში იგივე გადამრთველი რთავს და თიშავს კომენტარებზე პასუხებსა და შეხსენებებსაც.' },
            steps: { en: ['Open {AI assistant}.', 'Switch {AI assistant answers buyers} on or off.'], ka: ['გახსენით {AI assistant}.', 'ჩართეთ ან გათიშეთ {AI assistant answers buyers}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'test-assistant',
            q: { en: 'How do I test what the AI assistant will answer?', ka: 'როგორ გამოვცადო, რას უპასუხებს AI ასისტენტი?' },
            a: {
                en: 'Open “AI assistant” and press “Test your assistant”. Write as if you were a buyer: it is the same assistant that answers your real messages, using what you have filled in. Nothing is sent, and no order or booking is created. Under each answer you see whether it would have passed the chat to you. You get 20 test messages a day, and they do not use your plan’s AI replies. It works before you switch the assistant on. Only the owner sees this page.',
                ka: 'გახსენით „AI ასისტენტი“ და დააჭირეთ „გამოცადეთ ასისტენტი“. მისწერეთ, თითქოს მყიდველი ხართ: ეს იგივე ასისტენტია, რომელიც ნამდვილ შეტყობინებებს პასუხობს, თქვენი შევსებული ინფორმაციით. არაფერი იგზავნება და არ იქმნება შეკვეთა ან ჩაწერა. ყოველი პასუხის ქვეშ ჩანს, გადმოგცემდათ თუ არა ჩატს. დღეში 20 სატესტო შეტყობინება გაქვთ და ისინი გეგმის AI პასუხებს არ ხარჯავს. მუშაობს ასისტენტის ჩართვამდეც. ამ გვერდს მხოლოდ მფლობელი ხედავს.',
            },
        },
        {
            id: 'not-answering',
            q: { en: 'Why is the AI not answering a buyer?', ka: 'რატომ არ პასუხობს AI მყიდველს?' },
            a: { en: 'Go through these in order. One of them is nearly always the reason.', ka: 'გადაამოწმეთ თანმიმდევრობით. მიზეზი თითქმის ყოველთვის ერთ-ერთი მათგანია.' },
            steps: {
                en: [
                    'The switch {AI assistant answers buyers} is on, in {AI assistant}.',
                    'This month’s AI replies are not used up and your plan is paid. Check {Plan}.',
                    'The account is connected and does not say {Needs attention}.',
                    'Nobody from your team wrote in that chat in the last 30 minutes.',
                    'The chat was not taken over or handed to a person. If it was, press {Let AI answer} in the chat.',
                    'The buyer is not blocked or on the blacklist.',
                    'It is a direct message. Comments under posts are answered by your team.',
                ],
                ka: [
                    'გადამრთველი {AI assistant answers buyers} ჩართულია გვერდზე {AI assistant}.',
                    'ამ თვის AI პასუხები არ არის ამოწურული და გეგმა გადახდილია. შეამოწმეთ {Plan}.',
                    'ანგარიში დაკავშირებულია და არ აწერია {Needs attention}.',
                    'ბოლო 30 წუთში გუნდის არავის მიუწერია ამ ჩატში.',
                    'ჩატი არ არის აღებული ან ადამიანისთვის გადაცემული. თუ არის, ჩატში დააჭირეთ {Let AI answer}.',
                    'მყიდველი არ არის დაბლოკილი ან შავ სიაში.',
                    'ეს პირადი შეტყობინებაა. პოსტის კომენტარებს თქვენი გუნდი პასუხობს.',
                ],
            },
            link: { route: 'inbox.index', label: 'Chats', can: 'chats' },
        },
        {
            id: 'needs-person',
            q: { en: 'Why was a chat handed to me?', ka: 'რატომ გადმომეცა ჩატი მე?' },
            a: { en: 'The assistant hands a chat to your team when the buyer asks for a person, an order is ready to confirm, there is a return or problem, the AI is not sure, the buyer shares another page’s post, or a reply limit is reached. Those chats stay with you until you give them back. When a buyer shares one of your own posts, the AI reads its caption and picture and answers about it.', ka: 'ასისტენტი ჩატს გუნდს გადასცემს, როცა მყიდველი ადამიანს ითხოვს, შეკვეთა დასადასტურებლად მზადაა, არის დაბრუნება ან პრობლემა, AI დარწმუნებული არ არის, მყიდველმა სხვა გვერდის პოსტი გააზიარა, ან პასუხების ლიმიტი ამოიწურა. ასეთი ჩატი თქვენთან რჩება, სანამ არ დაუბრუნებთ. როცა მყიდველი თქვენს პოსტს აზიარებს, AI კითხულობს მის აღწერასა და სურათს და პოსტზე პასუხობს.' },
            steps: { en: ['Open the chat.', 'Answer the buyer, or create the order.', 'Press {Finished} when done, or {Let AI answer} to give it back.'], ka: ['გახსენით ჩატი.', 'უპასუხეთ მყიდველს ან შექმენით შეკვეთა.', 'დასრულებისას დააჭირეთ {Finished}, ან {Let AI answer}, რომ დაუბრუნოთ.'] },
            link: { route: 'inbox.index', label: 'Chats', can: 'chats' },
        },
        {
            id: 'who-answers',
            q: { en: 'How do we avoid two people answering the same chat?', ka: 'როგორ ავიცილოთ თავიდან, რომ ერთ ჩატს ორმა ადამიანმა უპასუხოს?' },
            a: { en: 'Whoever takes a chat first has it. Everyone else sees their name on it straight away and cannot write there. Starting to type in a free chat takes it too. One person can have several chats at once: they are all under {My chats}. If your colleague is away, open the chat and press {Answer instead}. A chat is free again when it is finished, or when the person has not written in it for 12 hours.', ka: 'ჩატი მისია, ვინც პირველი აიღებს. სხვები მაშინვე ხედავენ მის სახელს და იმ ჩატში ვეღარ წერენ. თავისუფალ ჩატში წერის დაწყებაც ჩატს თქვენზე გადმოიტანს. ერთ ადამიანს ერთდროულად რამდენიმე ჩატი შეიძლება ჰქონდეს: ყველა მათგანი აქ არის: {My chats}. თუ კოლეგა ადგილზე არ არის, გახსენით ჩატი და დააჭირეთ {Answer instead}. ჩატი ისევ თავისუფლდება, როცა დასრულდება ან როცა მის პასუხისმგებელს 12 საათია არაფერი მიუწერია.' },
            steps: { en: ['Open {Chats}.', 'Press {I will answer} on a chat.', 'Answer, then press {Finished}. To pass it on, press {Let a colleague answer}.'], ka: ['გახსენით {Chats}.', 'ჩატზე დააჭირეთ {I will answer}.', 'უპასუხეთ და დააჭირეთ {Finished}. თუ სხვას უთმობთ, დააჭირეთ {Let a colleague answer}.'] },
            link: { route: 'inbox.index', label: 'Chats', can: 'chats' },
        },
        {
            id: 'take-over',
            q: { en: 'How do I answer a chat myself while the AI is replying?', ka: 'AI პასუხობს, მე კი თავად მინდა პასუხი. როგორ მოვიქცე?' },
            a: { en: 'Take the chat over. The assistant stays quiet until you let it answer again. Writing a reply in the chat also takes it over.', ka: 'აიღეთ ჩატი. ასისტენტი გაჩუმდება, სანამ ისევ არ მისცემთ პასუხის ნებას. ჩატში პასუხის გაგზავნაც ჩატს თქვენზე გადმოიტანს.' },
            steps: { en: ['Open the chat.', 'Press {Take over}.', 'Write in {Write a reply…} and send.'], ka: ['გახსენით ჩატი.', 'დააჭირეთ {Take over}.', 'ჩაწერეთ ველში {Write a reply…} და გაგზავნეთ.'] },
        },
        {
            id: 'might-need-help',
            q: { en: 'What does “Might need help” mean?', ka: 'რას ნიშნავს „შეიძლება დახმარება სჭირდებოდეს“?' },
            a: { en: 'The assistant has answered that buyer many times. Check the buyer is not going in circles. After 20 replies in one chat (30 in a day) it goes to you.', ka: 'ასისტენტმა ამ მყიდველს ბევრჯერ უპასუხა. შეამოწმეთ, რომ საუბარი წრეზე არ ტრიალებს. ერთ საუბარში 20 (დღეში 30) პასუხის შემდეგ ჩატი თქვენ გადმოგეცემათ.' },
            steps: { en: ['Read the chat.', 'If all is well, press {Looks fine}.', 'If not, press {Take over}.'], ka: ['წაიკითხეთ ჩატი.', 'თუ ყველაფერი რიგზეა, დააჭირეთ {Looks fine}.', 'თუ არა, დააჭირეთ {Take over}.'] },
        },
        {
            id: 'ai-wrong',
            q: { en: 'The AI gave a wrong answer. How do I fix it?', ka: 'AI-მ არასწორი პასუხი გასცა. როგორ გამოვასწორო?' },
            a: { en: 'It answers from what is saved in the app, so correct the source and tell the buyer yourself.', ka: 'ის აპში შენახული ინფორმაციით პასუხობს, ამიტომ შეასწორეთ წყარო და მყიდველს თავად მიწერეთ.' },
            steps: {
                en: ['Press {Take over} and correct the answer to the buyer.', 'Check the product’s price, sizes, stock and description.', 'Check delivery, payment and return texts in {Shop details}.', 'Add the question and its right answer to {Common questions}.', 'Tell us on {Help and ideas} if it keeps happening.'],
                ka: ['დააჭირეთ {Take over} და მყიდველს სწორი პასუხი მიწერეთ.', 'შეამოწმეთ პროდუქტის ფასი, ზომები, მარაგი და აღწერა.', 'შეამოწმეთ მიწოდების, გადახდისა და დაბრუნების ტექსტები გვერდზე {Shop details}.', 'დაამატეთ კითხვა სწორი პასუხით განყოფილებაში {Common questions}.', 'თუ მეორდება, მოგვწერეთ გვერდზე {Help and ideas}.'],
            },
        },
        {
            id: 'greeting',
            q: { en: 'How do I change the assistant’s first message?', ka: 'როგორ შევცვალო ასისტენტის პირველი შეტყობინება?' },
            a: { en: 'Write your own text, or leave it empty to use the built-in one. A clinic sends its text for approval first: on {Shop details}, under {First message to patients}, press {Ask to change it}. Patients get it once BusinessOS approves it, and the consent question is always added at the end.', ka: 'ჩაწერეთ თქვენი ტექსტი, ან დატოვეთ ცარიელი და ჩაშენებული გამოიყენება. კლინიკა ტექსტს ჯერ დასამტკიცებლად აგზავნის: გვერდზე {Shop details}, განყოფილებაში {First message to patients}, დააჭირეთ {Ask to change it}. პაციენტები მას BusinessOS-ის დამტკიცების შემდეგ მიიღებენ, თანხმობის კითხვა კი ბოლოში ყოველთვის ემატება.' },
            steps: { en: ['Open {Shop details}.', 'Edit {First message to buyers}.', 'Press {Save}.'], ka: ['გახსენით {Shop details}.', 'შეცვალეთ {First message to buyers}.', 'დააჭირეთ {Save}.'] },
            link: { route: 'settings.shop', label: 'Shop details', can: 'manageShop' },
        },
        {
            id: 'block',
            q: { en: 'A buyer is wasting my AI replies. How do I stop it?', ka: 'მყიდველი ტყუილად ხარჯავს AI პასუხებს. როგორ შევაჩერო?' },
            a: { en: 'Block them from the AI: the assistant never answers them again, and they are put on the blacklist. You can still write to them yourself.', ka: 'დაბლოკეთ AI-სთვის: ასისტენტი მას აღარ უპასუხებს და ის შავ სიაში მოხვდება. თქვენ კვლავ შეგიძლიათ მიწერა.' },
            steps: { en: ['Open the chat.', 'Press {Block from AI}.', 'To undo it, press {Unblock}, then {Let AI answer}.'], ka: ['გახსენით ჩატი.', 'დააჭირეთ {Block from AI}.', 'გასაუქმებლად დააჭირეთ {Unblock}, შემდეგ {Let AI answer}.'] },
        },
        {
            id: 'window',
            q: { en: 'I cannot send a reply from BusinessOS. Why?', ka: 'BusinessOS-იდან პასუხს ვერ ვაგზავნი. რატომ?' },
            a: { en: 'Meta limits when a business may write. Apps may reply for 24 hours after the buyer’s last message; a person’s reply on Instagram and Messenger is allowed for 7 days; WhatsApp only for 24 hours. Also, a pasted-in chat is not linked to an account.', ka: 'Meta ზღუდავს, როდის შეიძლება ბიზნესმა მისწეროს. აპს პასუხის უფლება აქვს მყიდველის ბოლო შეტყობინებიდან 24 საათში; ადამიანის პასუხი Instagram-სა და Messenger-ში 7 დღემდე დასაშვებია; WhatsApp-ში მხოლოდ 24 საათი. ასევე, ჩასმული ჩატი ანგარიშთან დაკავშირებული არ არის.' },
            steps: { en: ['Press {Copy reply} or {Copy the reply}.', 'Open Instagram, Messenger or WhatsApp.', 'Paste and send it there.'], ka: ['დააჭირეთ {Copy reply} ან {Copy the reply}.', 'გახსენით Instagram, Messenger ან WhatsApp.', 'ჩასვით და იქიდან გაგზავნეთ.'] },
        },
        {
            id: 'import-chat',
            q: { en: 'How do I bring in old chats from before I connected?', ka: 'როგორ შემოვიტანო ძველი ჩატები, დაკავშირებამდე რომ იყო?' },
            a: { en: 'New messages arrive by themselves. Older ones can be imported one conversation at a time.', ka: 'ახალი შეტყობინებები თავისით მოდის. ძველი საუბრები სათითაოდ შეგიძლიათ შემოიტანოთ.' },
            steps: { en: ['Open {Chats}.', 'Press {Import a chat}.', 'Search and pick the conversation, then press {Import}.'], ka: ['გახსენით {Chats}.', 'დააჭირეთ {Import a chat}.', 'მოძებნეთ საუბარი და დააჭირეთ {Import}.'] },
            link: { route: 'inbox.index', label: 'Chats', can: 'chats' },
        },
        {
            id: 'saved-replies',
            q: { en: 'I type the same answers again and again. Can I save them?', ka: 'ერთსა და იმავე პასუხებს ხშირად ვწერ. შეიძლება შევინახო?' },
            a: { en: 'Yes, as saved replies. Tap one to put it into your reply and change it before sending.', ka: 'დიახ, შენახულ პასუხებად. დააჭირეთ, ჩაისმება პასუხის ველში და გაგზავნამდე შეცვლით.' },
            steps: { en: ['Open a chat and open {Saved replies}.', 'Press {New saved reply}.', 'Give it a {Name} and {Text}, then {Save}.'], ka: ['გახსენით ჩატი და {Saved replies}.', 'დააჭირეთ {New saved reply}.', 'შეავსეთ {Name} და {Text}, შემდეგ {Save}.'] },
        },
        {
            id: 'follow-up',
            q: { en: 'Does the app remind buyers who stop answering?', ka: 'შეახსენებს აპი მყიდველს, რომელმაც პასუხი შეწყვიტა?' },
            a: { en: 'Yes, once. About an hour after the last message, a buyer who asked the assistant about an item gets a short reminder that continues where they stopped: the size, the city or the order details. It is sent only in the daytime and within 24 hours of the buyer’s last message, and not to someone who refused, said they will think, already ordered or is talking to your team. Someone who only commented and never wrote back does not get one: Meta allows a single message per comment.', ka: 'დიახ, ერთხელ. ბოლო შეტყობინებიდან დაახლოებით ერთ საათში მყიდველი, რომელმაც ასისტენტს ნივთზე ჰკითხა, მიიღებს მოკლე შეხსენებას იქიდან, სადაც გაჩერდა: ზომა, ქალაქი ან შეკვეთის მონაცემები. შეხსენება იგზავნება მხოლოდ დღისით და მყიდველის ბოლო შეტყობინებიდან 24 საათში. არ ეგზავნება მას, ვინც უარი თქვა, მოფიქრება გადაწყვიტა, უკვე შეუკვეთა ან თქვენს გუნდს ესაუბრება. ვინც მხოლოდ კომენტარი დაწერა და აღარ მოგწერათ, შეხსენებას ვერ მიიღებს: Meta ერთ კომენტარზე ერთ შეტყობინებას უშვებს.' },
            steps: { en: ['Open {AI assistant}.', 'Switch {Remind buyers who go quiet} on or off.'], ka: ['გახსენით {AI assistant}.', 'ჩართეთ ან გათიშეთ {Remind buyers who go quiet}.'] },
            link: { route: 'settings.ai', label: 'AI assistant', can: 'manageShop' },
        },
        {
            id: 'comment-replies',
            q: { en: 'Can comments under my posts be answered automatically?', ka: 'შეიძლება პოსტების კომენტარებს ავტომატურად გაეცეს პასუხი?' },
            a: { en: 'Yes. When someone asks about the price, sizes, delivery and so on, they get a direct message from your template, filled in with the product in the post. Add your own words too, such as “+” or a karat number. Only simple questions are answered: anything unclear, praise, tagged friends and complaints are left to your team. If a simple question has no template, the AI assistant can write the answer; that counts toward your monthly AI replies. Comments written before you turn it on are not answered.', ka: 'დიახ. თუ ვინმე ფასს, ზომას, მიწოდებას ან სხვა რამეს იკითხავს, პირადში მიიღებს თქვენს შაბლონს, რომელიც პოსტში ნაჩვენები პროდუქტის მონაცემებით შეივსება. შეგიძლიათ თქვენი სიტყვებიც დაამატოთ, მაგალითად „+“ ან სინჯის ნომერი. პასუხი მხოლოდ მარტივ კითხვებს ეცემა: გაურკვეველი კომენტარები, შექება, მონიშნული მეგობრები და პრეტენზიები თქვენს გუნდს რჩება. თუ მარტივ კითხვას შაბლონი არ აქვს, პასუხს AI ასისტენტი დაწერს და ის თვის AI პასუხებში ჩაითვლება. ჩართვამდე დაწერილ კომენტარებს პასუხი არ გაეცემა.' },
            steps: { en: ['Open {AI assistant}, then {Comment replies}.', 'Read the ready templates and change them as you like.', 'Turn on {Answer comments in direct messages}.'], ka: ['გახსენით {AI assistant}, შემდეგ {Comment replies}.', 'წაიკითხეთ მზა შაბლონები და შეცვალეთ სურვილისამებრ.', 'ჩართეთ {Answer comments in direct messages}.'] },
            link: { route: 'settings.ai.comments', label: 'Comment replies', can: 'manageShop' },
            shopOnly: true,
        },
        {
            id: 'message-commenter',
            q: { en: 'How do I write privately to someone who commented, and see who already got a message?', ka: 'როგორ მივწერო პირადში კომენტარის ავტორს და როგორ ვნახო, ვის უკვე მიეწერა?' },
            a: { en: 'Open the post. Under each comment you see {Write privately}, or a green mark if the person already got a message; press the mark to open the chat. Meta allows one message per comment, within 7 days. The next one is possible when they write back.', ka: 'გახსენით პოსტი. თითო კომენტარის ქვეშ ჩანს {Write privately}, ან მწვანე ნიშანი, თუ ადამიანს უკვე მიეწერა; ნიშანზე დაჭერით ჩატი გაიხსნება. Meta თითო კომენტარზე ერთ შეტყობინებას უშვებს, 7 დღის განმავლობაში. შემდეგი მაშინ შეგეძლებათ, როცა გიპასუხებენ.' },
            steps: { en: ['Open {Posts} and press a post.', 'Press {Write privately} under the comment.', 'Write the message and press {Send privately}.'], ka: ['გახსენით {Posts} და დააჭირეთ პოსტს.', 'კომენტარის ქვეშ დააჭირეთ {Write privately}.', 'დაწერეთ შეტყობინება და დააჭირეთ {Send privately}.'] },
            link: { route: 'posts.index', label: 'Posts' },
        },
        {
            id: 'chat-order',
            q: { en: 'How do I turn a chat into an order?', ka: 'როგორ ვაქციო ჩატი შეკვეთად?' },
            a: { en: 'The app reads the items, phone and address from the chat and fills in the order for you.', ka: 'აპი ჩატიდან კითხულობს ნივთებს, ტელეფონსა და მისამართს და შეკვეთას თავად ავსებს.' },
            steps: { en: ['Open the chat.', 'Press {Create order}.', 'Check everything, then press {Save order} or {Confirm now}.'], ka: ['გახსენით ჩატი.', 'დააჭირეთ {Create order}.', 'გადაამოწმეთ და დააჭირეთ {Save order} ან {Confirm now}.'] },
        },
        {
            id: 'delete-chat',
            q: { en: 'How do I delete a chat?', ka: 'როგორ წავშალო ჩატი?' },
            a: { en: 'Deleting cannot be undone. If you only want it out of the way, mark it finished instead.', ka: 'წაშლა შეუქცევადია. თუ უბრალოდ თვალთახედვიდან მოშორება გინდათ, მონიშნეთ დასრულებულად.' },
            steps: { en: ['Open the chat.', 'Press {Delete chat} and confirm.'], ka: ['გახსენით ჩატი.', 'დააჭირეთ {Delete chat} და დაადასტურეთ.'] },
        },
    ],
};

export default section;
