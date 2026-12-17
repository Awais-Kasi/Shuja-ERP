/**
 * Plain-Urdu "Madad" (help) content for each screen, keyed by URL path prefix.
 * The Help Center picks the longest matching prefix, otherwise the general entry.
 * A ':id' segment stands for one record's number, so '/sales/invoices/:id' is a
 * single bill's page (the screen the owner lands on after Nai Bikri) while
 * '/sales/invoices' stays the list.
 * One place to maintain friendly, non-accountant guidance for the whole app.
 *
 * Use each screen's canonical name (the same word as its menu entry and page
 * title) and only mention buttons that really exist on that screen.
 */
export type HelpStep = { text: string; note?: string };

export type HelpEntry = {
    title: string;
    intro: string;
    steps: HelpStep[];
};

const GENERAL: HelpEntry = {
    title: 'Is software ko kaise chalayein',
    intro: 'Ghabrayein nahi — rozana ke kaam bohat aasaan hain. Neeche tareeqa hai.',
    steps: [
        {
            text: '"Ghar" ke bade rangeen buttons ("Jaldi Kaam") se rozana ka har kaam shuru karein.',
        },
        {
            text: 'Computer par menu baayein (left) taraf hai. Phone par neeche patti hai: Ghar | Udhaar | Nai Bikri | Hisaab | Menu — baqi sab screens "Menu" mein hain.',
            note: 'Aasaan mode mein Gahak, Supplier, Maal aur Mulazim ki list menu ke "Aur" hisse mein hai.',
        },
        {
            text: 'Maal bechna ho to "Nai Bikri", khareedna ho to "Nai Khareed". Gahak se paisa aaye to "Paisa Aaya", supplier ko dein to "Paisa Diya".',
        },
        {
            text: 'Kis se kitna lena hai aur kis ko kitna dena hai — "Udhaar (Lena / Dena)" kholein.',
        },
        {
            text: 'Upar "Dhoondo" mein kisi gahak, maal ya bill ka naam likh kar seedha khol sakte hain.',
        },
        {
            text: 'Kabhi samajh na aaye to har screen par yeh "Madad" button dabayein.',
            note: 'Aap abhi wohi dekh rahe hain 🙂',
        },
    ],
};

const ENTRIES: Array<{ match: string; entry: HelpEntry }> = [
    {
        match: '/dashboard',
        entry: {
            title: 'Ghar',
            intro: 'Yeh aap ke poore karobar ki ek nazar hai — aur rozana ke kaam ka shortcut.',
            steps: [
                {
                    text: '"Jaldi Kaam" ke bade rangeen buttons se seedha bikri, khareed, paisa, kharcha, tankhwa ya udhaar likhein.',
                },
                {
                    text: 'Upar ki patti: aaj ki Bikri, aaj kitna Paisa Aaya aur aaj ka Kharcha.',
                },
                {
                    text: 'Rangeen cards: kitna Cash aur Bank mein hai, gahak se kitna lena hai, supplier ko kitna dena hai.',
                },
                {
                    text: '"Maal khatam ho raha hai" — jo maal kam reh gaya hai woh yahan dikhta hai.',
                },
                {
                    text: '"Haal hi ke Kaam" mein aakhri entries hain — kisi par dabayein to us ka bill ya raseed khul jayegi. "Sab dekhein" se "Aaj ka Hisaab" khulta hai.',
                },
                {
                    text: 'Gahak, Supplier, Maal ya Mulazim ki ginti wale dabbe dabayein to un ki list khul jayegi.',
                },
            ],
        },
    },
    {
        match: '/sales/quick',
        entry: {
            title: 'Nai Bikri',
            intro: 'Jab aap kisi ko maal bechein, yahan se ek hi screen par poori bikri likh dein.',
            steps: [
                {
                    text: 'Gahak chunein. Naqd (phutkar) bikri ho to "Cash Walk-in" hi rehne dein. Naya gahak ho to "+ Naya" dabayein.',
                },
                { text: 'Maal chunein aur Tadaad (kitna becha) likhein.' },
                {
                    text: 'Rate khud aa jata hai — zaroorat ho to badal dein.',
                    note: 'Rate "Maal" screen par likhe "Bikri Rate" se aata hai.',
                },
                {
                    text: 'Agar abhi paisa mil gaya hai to "Paisa mila" mein woh raqam likhein. Udhaar hai to khaali chhor dein.',
                },
                { text: 'Neeche "Bikri Pakki Karein" dabayein. Ho gaya!' },
            ],
        },
    },
    {
        match: '/purchase/quick',
        entry: {
            title: 'Nai Khareed',
            intro: 'Jab aap maal khareedein, yahan se ek screen par maal + bill + paisa likh dein.',
            steps: [
                {
                    text: 'Supplier (jis se maal liya) chunein. Naya supplier ho to "+ Naya" dabayein.',
                },
                {
                    text: 'Maal chunein, kitna aaya (Tadaad) aur kya rate tha woh likhein.',
                },
                {
                    text: 'Agar abhi paisa de diya to "Paisa diya" mein woh raqam likhein, warna khaali chhor dein (udhaar).',
                },
                { text: '"Khareed Pakki Karein" dabayein.' },
            ],
        },
    },
    {
        match: '/expenses',
        entry: {
            title: 'Saare Kharchay',
            intro: 'Aap ke likhe hue saare kharchay — upar is mahine ka kul kharcha.',
            steps: [
                {
                    text: 'Purane kharchay dekhne hon to "Se" / "Tak" tareekh chun kar "Dikhayein" dabayein.',
                },
                {
                    text: 'Raqam, qism, Cash/Bank, tareekh ya note ghalat likha gaya ho to us ki line par "Badlein" dabayein, theek karein aur "Tabdeeli Pakki Karein" dabayein.',
                    note: 'Purana kharcha kata hua dikhega ("Badal diya → naya number") aur theek kiya hua us ki jagah aa jayega.',
                },
                {
                    text: 'Kharcha hua hi nahi tha (ghalti se likh diya) to us ki line par "Wapas" dabayein — paisa wapas Cash/Bank mein aa jayega aur kharcha kul se nikal jayega.',
                    note: 'Kuch mitaya nahi jata — wapas kiya hua kharcha list mein kata hua dikhta hai, taake record saaf rahe.',
                },
                { text: 'Naya kharcha "Nai Kharcha" se likhein.' },
            ],
        },
    },
    {
        match: '/expense',
        entry: {
            title: 'Nai Kharcha',
            intro: 'Business ka kharcha (kiraya, bijli, transport, mazdoori, chai-paani) yahan likhein — accounting khud ho jayegi.',
            steps: [
                {
                    text: 'Upar se kharche ki qism chunein (Kiraya, Bijli, Transport, Mazdoori…).',
                },
                {
                    text: 'Apni qism na mile to "Nayi Qism" dabayein aur naam likhein (maslan "Generator ka diesel") — aage se hamesha nazar aayegi.',
                },
                { text: 'Kitna kharcha hua woh Raqam likhein.' },
                {
                    text: 'Cash ya Bank — jahan se paisa diya woh dabayein. Bank dabane par neeche se kaunsa bank account, woh chunein.',
                },
                {
                    text: '"Kharcha Pakka Karein" dabayein — "Aaj ka Hisaab" mein khud shamil ho jayega.',
                },
                {
                    text: 'Save karte hi "Saare Kharchay" khul jayega — galti ho to wahin us kharche par "Badlein" ya "Wapas" dabayein.',
                },
            ],
        },
    },
    {
        match: '/expenses/:id/edit',
        entry: {
            title: 'Kharcha Badlein',
            intro: 'Pehle likha hua kharcha theek karein — raqam, qism, Cash/Bank, tareekh ya note.',
            steps: [
                {
                    text: 'Jo cheez ghalat hai sirf woh badlein, baqi waisa hi rehne dein.',
                },
                {
                    text: '"Tabdeeli Pakki Karein" dabayein.',
                    note: 'Purana kharcha us ke apne din se hat jata hai aur theek kiya hua us ki jagah likha jata hai — Aaj ka Hisaab aur reports khud theek ho jati hain.',
                },
                {
                    text: 'Kharcha hua hi nahi tha to yahan nahi — "Saare Kharchay" mein us ki line par "Wapas" dabayein.',
                },
            ],
        },
    },
    {
        match: '/transfer',
        entry: {
            title: 'Cash ↔ Bank (Paisa ek khate se doosre mein)',
            intro: 'Cash bank mein jama karwaya, bank se cash nikala, ya ek bank se doosre mein bheja — yahan likhein. Yeh na kamai hai na kharcha.',
            steps: [
                {
                    text: 'Upar "Kya hua?" mein se chunein: Cash bank mein jama, Bank se cash nikala, ya Ek bank se doosre mein.',
                },
                {
                    text: '"Kahan se nikla?" aur "Kahan mein gaya?" check karein — bank ho to kaunsa bank account, woh chunein. Har khate ke neeche us mein abhi kitna paisa hai, woh likha hai.',
                },
                {
                    text: 'Raqam aur tareekh likhein. Deposit slip ya cheque number Note mein likh sakte hain.',
                },
                {
                    text: '"Pakka Karein" dabayein. Galti ho to "Pichhli Entries" mein us line par "Wapas" dabayein.',
                },
            ],
        },
    },
    {
        match: '/bank-accounts',
        entry: {
            title: 'Bank aur Cash',
            intro: 'Aap ke saare bank accounts aur cash — har ek mein kitna paisa hai.',
            steps: [
                {
                    text: '"Naya Bank Account" dabayein aur bank ka naam likhein (maslan HBL, Meezan Bank). Account number zaroori nahi.',
                },
                {
                    text: 'Ab Nai Kharcha, Paisa Aaya / Diya, Nai Bikri, Nai Khareed, Tankhwa aur Dihari par "Bank" dabane se poochha jayega ke kaunsa bank account.',
                },
                {
                    text: 'Pehle se bana "Bank Accounts" khata "Badlein" se apne bank ka naam de dein.',
                },
                {
                    text: 'Jo account band ho gaya ho us ka "Chalu hai" nishan hata dein — lekin pehle us ka paisa doosre khate mein ho.',
                },
            ],
        },
    },
    {
        match: '/hr/tankhwa/list',
        entry: {
            title: 'Di gayi Tankhwa',
            intro: 'Jo tankhwa aap de chuke hain — kis mulazim ko, kis mahine ki aur kitni.',
            steps: [
                {
                    text: 'Purani tankhwa dekhni ho to "Se" / "Tak" tareekh chun kar "Dikhayein" dabayein.',
                },
                {
                    text: 'Galat tankhwa di gayi ho to us line par "Wapas" dabayein — ulta voucher ban jayega.',
                },
                { text: 'Nayi tankhwa "Tankhwa Dein" se dein.' },
            ],
        },
    },
    {
        match: '/hr/tankhwa',
        entry: {
            title: 'Tankhwa Dein',
            intro: 'Mulazim ko mahana tankhwa dena yahan se — ek click. Accounting khud ho jayegi.',
            steps: [
                { text: 'Mulazim chunein — us ki tankhwa khud bhar jayegi.' },
                { text: 'Zaroorat ho to Raqam badal dein.' },
                {
                    text: 'Cash ya Bank chunein, aur kis mahine ki tankhwa hai woh chunein.',
                    note: 'Agar is mahine ki tankhwa pehle hi di ja chuki ho to software aap ko bata dega — ghalti se do baar nahi jayegi.',
                },
                {
                    text: '"Tankhwa Dein" dabayein — "Aaj ka Hisaab" mein aa jayegi, aur Ghar par "Is Mahine ki Tankhwa" mein jud jayegi.',
                },
            ],
        },
    },
    {
        match: '/hr/wages',
        entry: {
            title: 'Dihari',
            intro: 'Fi KG kaam karne wale mazdoor — har mazdoor ka apna khata. Bas do kaam: Kaam likhein → Paisa dein.',
            steps: [
                {
                    text: 'Naya mazdoor ho to "Naya Mazdoor" dabayein — naam, phone aur rate fi KG.',
                },
                {
                    text: 'Mazdoor ke naam par dabayein — us ka Dihari Khata khul jayega.',
                },
                {
                    text: '"Kaam Likhein": tareekh aur kitne KG kaam kiya — raqam (KG × rate) khud ban kar us ke khate mein jama ho jayegi.',
                },
                {
                    text: 'Paisa dena ho to "Paisa Dein" dabayein — raqam aur Cash / Bank chunein.',
                },
                {
                    text: '"Baqi" woh raqam hai jo aap ne is mazdoor ko abhi deni hai.',
                },
                {
                    text: 'Kaam ya paisa galat likha gaya ho to khate mein us line par "Wapas" dabayein — line kat jayegi aur Baqi theek ho jayega.',
                },
            ],
        },
    },
    {
        match: '/hr/attendance',
        entry: {
            title: 'Hazri',
            intro: 'Rozana ki hazri — sab mulazim pehle se "Hazir" lage hote hain.',
            steps: [
                {
                    text: 'Upar Tareekh dekh lein — aaj ki tareekh pehle se lagi hoti hai.',
                },
                {
                    text: 'Sab Hazir pehle se hain — sirf jo ghair-hazir tha, chutti par tha ya aadha din aaya, us ki Halat badlein.',
                },
                { text: '"Hazri Save Karein" dabayein. Bas!' },
            ],
        },
    },
    {
        match: '/hr/employees',
        entry: {
            title: 'Mulazim',
            intro: 'Aap ke mulazimon (staff) ki list — naam, kaam aur mahana tankhwa.',
            steps: [
                {
                    text: '"Naya Mulazim" se naya mulazim banayein — naam, kaam aur mahana tankhwa.',
                },
                {
                    text: 'Tankhwa ya phone badalna ho to mulazim ki line par "Badlein" dabayein.',
                },
                {
                    text: 'Har mahine tankhwa "Tankhwa Dein" screen se dein — tankhwa khud bhar jayegi.',
                },
                {
                    text: 'Fi KG (dihari) wale mazdoor "Dihari" screen par alag rakhe jate hain.',
                },
            ],
        },
    },
    {
        match: '/udhaar',
        entry: {
            title: 'Udhaar (Lena / Dena)',
            intro: 'Ek nazar mein: kis gahak se paisa lena hai, aur kis supplier ko dena hai.',
            steps: [
                {
                    text: 'Upar "Lena hai" dabayein — har gahak ke saamne woh raqam jo us ne aap ko deni hai.',
                },
                {
                    text: '"Dena hai" dabayein — har supplier ko aap ne kitna dena hai.',
                },
                {
                    text: 'Paisa aaye ya dein to us naam ke saamne "Paisa Aaya" / "Paisa Diya" dabayein — udhaar khud kam ho jayega.',
                },
                {
                    text: '"Khata" se us ka poora hisaab dekhein. WhatsApp button se gahak ko yaad-dehani bhej sakte hain.',
                },
            ],
        },
    },
    {
        match: '/day-book',
        entry: {
            title: 'Aaj ka Hisaab',
            intro: 'Aaj din bhar kya hua — ek safhe par.',
            steps: [
                {
                    text: 'Aaj kitni Bikri hui, kitna Kharcha, kitna paisa aaya aur gaya.',
                },
                {
                    text: 'Upar tareekh badal kar (ya ‹ › daba kar) kisi bhi din ka hisaab dekhein.',
                },
                {
                    text: 'Neeche us din ki saari entries hain — kisi entry ko dabayein to us ka bill ya raseed khul jayegi.',
                },
                {
                    text: 'Upar "Print / PDF" se us din ka hisaab chaap sakte hain.',
                },
            ],
        },
    },
    {
        match: '/sales/receipts/create',
        entry: {
            title: 'Gahak se Paisa Aaya',
            intro: 'Jab koi gahak aap ko paisa de, yahan likhein.',
            steps: [
                {
                    text: 'Gahak chunein jis ne paisa diya. "Udhaar" screen se aayein to gahak pehle se chuna hota hai.',
                },
                {
                    text: 'Kitna paisa aaya (Raqam) aur Cash ya Bank — woh chunein.',
                },
                {
                    text: '"Paisa Pakka Karein" dabayein — us ka udhaar khud kam ho jayega.',
                },
            ],
        },
    },
    {
        match: '/sales/receipts/:id',
        entry: {
            title: 'Paisa Aaya ki Raseed',
            intro: 'Gahak se aaye paise ki raseed — kitna aaya, kis bill mein laga aur kitna advance (peshgi) raha.',
            steps: [
                {
                    text: '"WhatsApp par raseed bhejein" se gahak ko raseed bhej dein.',
                },
                {
                    text: 'Ghalat likha gaya ho to "Galti? Wapas karein" dabayein — entry cancel ho jayegi aur gahak ka udhaar wapas barh jayega. Phir sahi raqam dobara likhein.',
                },
                {
                    text: 'Naya paisa aaye to Ghar par "Paisa Aaya" dabayein.',
                },
            ],
        },
    },
    {
        match: '/sales/receipts',
        entry: {
            title: 'Paisa Aaya ki List',
            intro: 'Gahakon se aaye saare paison ki list.',
            steps: [
                { text: 'Kisi par dabayein to poori raseed khul jayegi.' },
                {
                    text: 'Naya paisa aaye to Ghar par "Paisa Aaya" button dabayein.',
                },
            ],
        },
    },
    {
        match: '/purchase/payments/create',
        entry: {
            title: 'Supplier ko Paisa Diya',
            intro: 'Jab aap kisi supplier ko paisa dein, yahan likhein.',
            steps: [
                {
                    text: 'Supplier chunein jise paisa diya. "Udhaar" screen se aayein to supplier pehle se chuna hota hai.',
                },
                {
                    text: 'Kitna diya (Raqam) aur Cash ya Bank se — woh chunein.',
                },
                {
                    text: '"Paisa Pakka Karein" dabayein — us ka dena khud kam ho jayega.',
                },
            ],
        },
    },
    {
        match: '/purchase/payments/:id',
        entry: {
            title: 'Paisa Diya ki Raseed',
            intro: 'Supplier ko diye paise ki raseed — kitna diya, kis bill mein laga aur kitna advance (peshgi) gaya.',
            steps: [
                {
                    text: '"WhatsApp par raseed bhejein" se supplier ko raseed bhej dein.',
                },
                {
                    text: 'Ghalat likha gaya ho to "Galti? Wapas karein" dabayein — entry cancel ho jayegi aur supplier ka dena wapas barh jayega. Phir sahi raqam dobara likhein.',
                },
                {
                    text: 'Naya paisa dein to Ghar par "Paisa Diya" dabayein.',
                },
            ],
        },
    },
    {
        match: '/purchase/payments',
        entry: {
            title: 'Paisa Diya ki List',
            intro: 'Suppliers ko diye gaye saare paison ki list.',
            steps: [
                { text: 'Kisi par dabayein to poori raseed khul jayegi.' },
                {
                    text: 'Naya paisa dein to Ghar par "Paisa Diya" button dabayein.',
                },
            ],
        },
    },
    {
        match: '/sales/invoices/:id',
        entry: {
            title: 'Bikri ka Bill',
            intro: 'Ek bikri ka poora bill — kis gahak ko, kaunsa maal, kitni raqam, kitna wusool hua aur kitna baqi hai.',
            steps: [
                {
                    text: '"Print / PDF" se bill chaapein ya PDF bana kar rakh lein.',
                },
                {
                    text: '"WhatsApp par bhejein" se gahak ko bill ki raqam aur baqi bhej dein.',
                },
                {
                    text: 'Gahak baad mein paisa de to Ghar par "Paisa Aaya" dabayein — us ka udhaar khud kam ho jayega.',
                },
                { text: 'Agli bikri ke liye "Nai Bikri" dabayein.' },
                {
                    text: 'Bill galat ban gaya ho to "Galti? Cancel karein" dabayein — maal stock mein wapas aa jayega aur ulta voucher ban jayega.',
                    note: 'Is bill par jo paisa aaya tha woh ya to wapas ho jayega, ya gahak ke khate mein advance ban kar agle bill mein lag jayega.',
                },
            ],
        },
    },
    {
        match: '/sales/invoices',
        entry: {
            title: 'Bikri ke Bill',
            intro: 'Aap ke saare bikri ke bill — naye sab se upar.',
            steps: [
                {
                    text: 'Kisi bill par dabayein to poora bill khulega — wahan "Print / PDF" se chaap sakte hain.',
                },
                {
                    text: 'Purana bill dhoondna ho to upar "Dhoondo" mein bill no. ya gahak ka naam likhein, ya "Se" / "Tak" tareekh chun kar "Dikhayein" dabayein. Neeche "Agle »" se agla safha khulta hai.',
                },
                {
                    text: 'Nayi bikri "Nai Bikri" se likhein — yeh sab se aasaan hai.',
                },
                {
                    text: 'Gahak maal wapas kare to "Gahak se Wapsi" screen use karein.',
                },
            ],
        },
    },
    {
        match: '/purchase/bills/:id',
        entry: {
            title: 'Khareed ka Bill',
            intro: 'Ek khareed ka poora bill — kis supplier se, kaunsa maal, kis rate par aur kitni raqam.',
            steps: [
                {
                    text: 'Supplier ko paisa dena ho to Ghar par "Paisa Diya" dabayein — us ka dena khud kam ho jayega.',
                },
                { text: 'Agli khareed ke liye "Nai Khareed" dabayein.' },
                {
                    text: 'Bill galat ban gaya ho to "Galti? Cancel karein" dabayein — chahein to saath us ki Maal-aamad bhi cancel ho jayegi.',
                },
            ],
        },
    },
    {
        match: '/purchase/bills',
        entry: {
            title: 'Khareed ke Bill',
            intro: 'Supplier se khareede maal ke saare bill — naye sab se upar.',
            steps: [
                {
                    text: 'Nayi khareed "Nai Khareed" se likhein — maal aur bill ek saath ban jate hain.',
                },
                {
                    text: 'Purana bill dhoondna ho to upar "Dhoondo" mein bill no. ya supplier ka naam likhein, ya "Se" / "Tak" tareekh chun kar "Dikhayein" dabayein.',
                },
                { text: 'Kisi bill par dabayein to poora bill khul jayega.' },
            ],
        },
    },
    {
        match: '/sales/returns',
        entry: {
            title: 'Gahak se Wapsi',
            intro: 'Jab gahak becha hua maal wapas kare — maal stock mein wapas aata hai aur gahak ka udhaar kam hota hai.',
            steps: [
                { text: '"Nayi Wapsi" dabayein.' },
                {
                    text: 'Gahak chunein, us ka bill chunein (agar ho), aur kitna maal wapas aaya woh likhein.',
                },
                { text: '"Wapsi Pakka Karein" dabayein. Ho gaya!' },
            ],
        },
    },
    {
        match: '/purchase/returns',
        entry: {
            title: 'Supplier ko Wapsi',
            intro: 'Jab aap khareeda hua maal supplier ko wapas karein — maal stock se nikalta hai aur supplier ka dena kam hota hai.',
            steps: [
                { text: '"Nayi Wapsi" dabayein.' },
                {
                    text: 'Supplier chunein, us ka bill chunein (agar ho), aur kitna maal wapas kiya woh likhein.',
                },
                { text: '"Wapsi Pakka Karein" dabayein. Ho gaya!' },
            ],
        },
    },
    {
        match: '/inventory/items',
        entry: {
            title: 'Maal',
            intro: 'Yahan aap apni cheezein (maal) banate aur un ka rate rakhte hain.',
            steps: [
                {
                    text: '"Naya Maal" se naya maal banayein — naam aur ikai (KG, piece).',
                },
                {
                    text: '"Bikri Rate" = jis rate par bechte hain (Nai Bikri mein khud aa jata hai). "Khareed Rate" = lagat.',
                },
                {
                    text: '"Kam ho to batao" mein hadd likhein — maal is se kam hote hi Ghar par alert aa jayega.',
                },
            ],
        },
    },
    {
        match: '/inventory/stock-balance',
        entry: {
            title: 'Maujooda Stock',
            intro: 'Abhi godown mein kaunsa maal kitna para hai, aur us ki qeemat.',
            steps: [
                {
                    text: 'Har maal ke saamne us ki Tadaad aur Qeemat likhi hai.',
                },
                {
                    text: 'Upar se Godown chunein to sirf us godown ka maal dikhega.',
                },
                {
                    text: 'Ginti mein farq ho ya maal toot jaye to "Stock Durusti" se theek karein.',
                },
            ],
        },
    },
    {
        match: '/inventory/adjustments',
        entry: {
            title: 'Stock Durusti',
            intro: 'Jab godown ki asal ginti software se na mile, maal toot jaye, ya shuru ka stock daalna ho — yahan theek karein.',
            steps: [
                {
                    text: '"Nayi Durusti" dabayein aur Wajah chunein (Ginti, Nuqsaan / Tuta, Shuruaati stock…).',
                },
                {
                    text: 'Maal aur Tadaad likhein — stock barhana ho to plus (+), kam karna ho to minus (−).',
                },
                {
                    text: '"Durusti Pakka Karein" dabayein — Maujooda Stock theek ho jayega.',
                },
                {
                    text: 'Durusti galat ho gayi ho to us ko khol kar "Galti? Cancel karein" dabayein — stock pehle jaisa ho jayega.',
                },
            ],
        },
    },
    {
        match: '/sales/customers',
        entry: {
            title: 'Gahak',
            intro: 'Aap ke gahakon ki list.',
            steps: [
                {
                    text: '"Naya Gahak" se naya gahak banayein — naam aur phone kaafi hai.',
                },
                {
                    text: 'Kis gahak se kitna lena hai — "Udhaar (Lena / Dena)" kholein; wahan us ke naam ke saamne "Khata" se poora hisaab dekhein.',
                },
            ],
        },
    },
    {
        match: '/purchase/suppliers',
        entry: {
            title: 'Supplier',
            intro: 'Jin se aap maal khareedte hain un ki list.',
            steps: [
                {
                    text: '"Naya Supplier" se naya supplier banayein — naam aur phone.',
                },
                {
                    text: 'Kis supplier ko kitna dena hai — "Udhaar (Lena / Dena)" mein "Dena hai" dabayein; wahan "Khata" se poora hisaab dekhein.',
                },
            ],
        },
    },
    {
        match: '/sales/customer-ledger',
        entry: {
            title: 'Gahak ka Khata',
            intro: 'Gahak ke saath har lain-dain — kab maal diya, kab paisa aaya, aur ab kitna baqi hai.',
            steps: [
                {
                    text: 'List mein gahak ke naam par dabayein to us ka poora Khata khul jayega.',
                },
                {
                    text: 'Khate mein upar "Se" aur "Tak" tareekhein chun kar "Dikhayein" dabayein — sirf us muddat ka hisaab dikhega.',
                },
                {
                    text: '"Ab tak Lena hai" = jo yeh gahak abhi aap ko dega. Kisi line par dabayein to us ka bill ya raseed khul jayegi.',
                },
            ],
        },
    },
    {
        match: '/purchase/supplier-ledger',
        entry: {
            title: 'Supplier ka Khata',
            intro: 'Supplier ke saath har lain-dain — kab maal liya, kab paisa diya, aur ab kitna dena baqi hai.',
            steps: [
                {
                    text: 'List mein supplier ke naam par dabayein to us ka poora Khata khul jayega.',
                },
                {
                    text: 'Khate mein upar "Se" aur "Tak" tareekhein chun kar "Dikhayein" dabayein — sirf us muddat ka hisaab dikhega.',
                },
                {
                    text: '"Ab tak Dena hai" = jo aap ne abhi is supplier ko dena hai. Kisi line par dabayein to us ka bill ya raseed khul jayegi.',
                },
            ],
        },
    },
    {
        match: '/accounting/income-statement',
        entry: {
            title: 'Nafa-Nuksan',
            intro: 'Kisi bhi muddat mein karobar ko kitna nafa ya nuksan hua.',
            steps: [
                {
                    text: 'Upar "Se" aur "Tak" mein tareekhein chunein — jaise is mahine ki pehli tareekh se aaj tak.',
                },
                {
                    text: 'Bikri mein se maal ki lagat aur saare kharche nikal kar asal nafa banta hai.',
                },
                {
                    text: 'Sab se neeche wali line asal Nafa hai — agar minus (−) mein ho to nuksan hua.',
                },
            ],
        },
    },
    {
        match: '/reports',
        entry: {
            title: 'Saare Reports',
            intro: 'Karobar ki tafseeli reportein — nafa-nuksan, khata, stock waghera.',
            steps: [
                {
                    text: 'Apni pasand ki report chunein — jaise Nafa-Nuksan ya Maujooda Stock.',
                },
                {
                    text: 'Har report ko upar "Print / PDF" se chaap sakte ya PDF bana sakte hain.',
                },
            ],
        },
    },
];

/**
 * Does `match` cover `path`? Whole path segments only: '/sales/receipts' covers
 * '/sales/receipts/12' but never a different screen that merely starts with the
 * same letters. A ':id' segment matches one record number only, so
 * '/sales/invoices/:id' covers '/sales/invoices/12' but not '/sales/invoices/create'.
 */
function covers(path: string, match: string): boolean {
    const got = path.split('/');
    const want = match.split('/');
    if (got.length < want.length) return false;
    return want.every((seg, i) =>
        seg === ':id' ? /^\d+$/.test(got[i]) : seg === got[i],
    );
}

/** Returns the help entry for a given URL path (longest-prefix match, else general). */
export function helpForPath(path: string): HelpEntry {
    const clean = (path.split(/[?#]/)[0] || '/').replace(/\/+$/, '') || '/';
    let best: { len: number; entry: HelpEntry } | null = null;
    for (const { match, entry } of ENTRIES) {
        if (covers(clean, match) && (!best || match.length > best.len)) {
            best = { len: match.length, entry };
        }
    }
    return best?.entry ?? GENERAL;
}
