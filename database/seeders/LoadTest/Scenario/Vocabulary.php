<?php

namespace Database\Seeders\LoadTest\Scenario;

class Vocabulary
{
    public const LOCALES = ['ar', 'bn', 'hi'];

    public const DEPARTMENTS = [
        'Electronics' => [
            'locales' => ['ar' => 'إلكترونيات', 'bn' => 'ইলেকট্রনিক্স', 'hi' => 'इलेक्ट्रॉनिक्स'],
            'units' => ['pc', 'pair'],
            'price' => [25, 1800],
            'nouns' => [
                'Smartphone' => ['ar' => 'هاتف ذكي', 'bn' => 'স্মার্টফোন', 'hi' => 'स्मार्टफोन'],
                'Laptop' => ['ar' => 'حاسوب محمول', 'bn' => 'ল্যাপটপ', 'hi' => 'लैपटॉप'],
                'Headphones' => ['ar' => 'سماعات رأس', 'bn' => 'হেডফোন', 'hi' => 'हेडफ़ोन'],
                'Smart Watch' => ['ar' => 'ساعة ذكية', 'bn' => 'স্মার্ট ঘড়ি', 'hi' => 'स्मार्ट घड़ी'],
                'Power Bank' => ['ar' => 'بنك طاقة', 'bn' => 'পাওয়ার ব্যাংক', 'hi' => 'पावर बैंक'],
                'Bluetooth Speaker' => ['ar' => 'مكبر صوت بلوتوث', 'bn' => 'ব্লুটুথ স্পিকার', 'hi' => 'ब्लूटूथ स्पीकर'],
            ],
        ],
        'Fashion' => [
            'locales' => ['ar' => 'أزياء', 'bn' => 'ফ্যাশন', 'hi' => 'फैशन'],
            'units' => ['pc', 'set'],
            'price' => [8, 220],
            'nouns' => [
                'Shirt' => ['ar' => 'قميص', 'bn' => 'শার্ট', 'hi' => 'शर्ट'],
                'Dress' => ['ar' => 'فستان', 'bn' => 'পোশাক', 'hi' => 'ड्रेस'],
                'Jeans' => ['ar' => 'جينز', 'bn' => 'জিন্স', 'hi' => 'जींस'],
                'Jacket' => ['ar' => 'سترة', 'bn' => 'জ্যাকেট', 'hi' => 'जैकेट'],
                'Sneakers' => ['ar' => 'حذاء رياضي', 'bn' => 'স্নিকার্স', 'hi' => 'स्नीकर्स'],
                'Handbag' => ['ar' => 'حقيبة يد', 'bn' => 'হ্যান্ডব্যাগ', 'hi' => 'हैंडबैग'],
            ],
        ],
        'Home & Kitchen' => [
            'locales' => ['ar' => 'المنزل والمطبخ', 'bn' => 'ঘর ও রান্নাঘর', 'hi' => 'घर और रसोई'],
            'units' => ['pc', 'set'],
            'price' => [6, 450],
            'nouns' => [
                'Blender' => ['ar' => 'خلاط', 'bn' => 'ব্লেন্ডার', 'hi' => 'ब्लेंडर'],
                'Cookware Set' => ['ar' => 'طقم أواني طهي', 'bn' => 'রান্নার পাত্র সেট', 'hi' => 'कुकवेयर सेट'],
                'Table Lamp' => ['ar' => 'مصباح طاولة', 'bn' => 'টেবিল ল্যাম্প', 'hi' => 'टेबल लैंप'],
                'Kettle' => ['ar' => 'غلاية', 'bn' => 'কেটলি', 'hi' => 'केतली'],
                'Bedsheet' => ['ar' => 'شرشف سرير', 'bn' => 'বিছানার চাদর', 'hi' => 'बेडशीट'],
                'Water Purifier' => ['ar' => 'منقي مياه', 'bn' => 'পানি বিশুদ্ধকারী', 'hi' => 'वाटर प्यूरीफायर'],
            ],
        ],
        'Beauty' => [
            'locales' => ['ar' => 'الجمال', 'bn' => 'সৌন্দর্য', 'hi' => 'सौंदर्य'],
            'units' => ['pc', 'ml', 'gm'],
            'price' => [3, 120],
            'nouns' => [
                'Lipstick' => ['ar' => 'أحمر شفاه', 'bn' => 'লিপস্টিক', 'hi' => 'लिपस्टिक'],
                'Face Cream' => ['ar' => 'كريم وجه', 'bn' => 'ফেস ক্রিম', 'hi' => 'फेस क्रीम'],
                'Sunscreen' => ['ar' => 'واقي شمس', 'bn' => 'সানস্ক্রিন', 'hi' => 'सनस्क्रीन'],
                'Perfume' => ['ar' => 'عطر', 'bn' => 'পারফিউম', 'hi' => 'परफ्यूम'],
                'Shampoo' => ['ar' => 'شامبو', 'bn' => 'শ্যাম্পু', 'hi' => 'शैम्पू'],
                'Face Wash' => ['ar' => 'غسول وجه', 'bn' => 'ফেস ওয়াশ', 'hi' => 'फेस वॉश'],
            ],
        ],
        'Sports & Outdoors' => [
            'locales' => ['ar' => 'الرياضة والهواء الطلق', 'bn' => 'খেলাধুলা ও আউটডোর', 'hi' => 'खेल और आउटडोर'],
            'units' => ['pc', 'pair', 'set'],
            'price' => [5, 300],
            'nouns' => [
                'Yoga Mat' => ['ar' => 'حصيرة يوغا', 'bn' => 'যোগ ম্যাট', 'hi' => 'योगा मैट'],
                'Football' => ['ar' => 'كرة قدم', 'bn' => 'ফুটবল', 'hi' => 'फुटबॉल'],
                'Dumbbell' => ['ar' => 'دمبل', 'bn' => 'ডাম্বেল', 'hi' => 'डम्बल'],
                'Cricket Bat' => ['ar' => 'مضرب كريكيت', 'bn' => 'ক্রিকেট ব্যাট', 'hi' => 'क्रिकेट बैट'],
                'Running Shoes' => ['ar' => 'حذاء جري', 'bn' => 'রানিং জুতা', 'hi' => 'रनिंग शूज़'],
                'Cycling Helmet' => ['ar' => 'خوذة دراجة', 'bn' => 'সাইক্লিং হেলমেট', 'hi' => 'साइकिलिंग हेलमेट'],
            ],
        ],
        'Grocery' => [
            'locales' => ['ar' => 'البقالة', 'bn' => 'মুদি', 'hi' => 'किराना'],
            'units' => ['kg', 'gm', 'ltr', 'pc'],
            'price' => [1, 40],
            'nouns' => [
                'Basmati Rice' => ['ar' => 'أرز بسمتي', 'bn' => 'বাসমতি চাল', 'hi' => 'बासमती चावल'],
                'Green Tea' => ['ar' => 'شاي أخضر', 'bn' => 'গ্রিন টি', 'hi' => 'ग्रीन टी'],
                'Olive Oil' => ['ar' => 'زيت زيتون', 'bn' => 'অলিভ অয়েল', 'hi' => 'जैतून का तेल'],
                'Honey' => ['ar' => 'عسل', 'bn' => 'মধু', 'hi' => 'शहद'],
                'Coffee Beans' => ['ar' => 'حبوب قهوة', 'bn' => 'কফি বিন', 'hi' => 'कॉफी बीन्स'],
                'Dates' => ['ar' => 'تمر', 'bn' => 'খেজুর', 'hi' => 'खजूर'],
            ],
        ],
        'Furniture' => [
            'locales' => ['ar' => 'الأثاث', 'bn' => 'আসবাবপত্র', 'hi' => 'फर्नीचर'],
            'units' => ['pc', 'set'],
            'price' => [30, 1500],
            'nouns' => [
                'Sofa' => ['ar' => 'أريكة', 'bn' => 'সোফা', 'hi' => 'सोफ़ा'],
                'Dining Table' => ['ar' => 'طاولة طعام', 'bn' => 'ডাইনিং টেবিল', 'hi' => 'डाइनिंग टेबल'],
                'Office Chair' => ['ar' => 'كرسي مكتب', 'bn' => 'অফিস চেয়ার', 'hi' => 'ऑफिस चेयर'],
                'Bookshelf' => ['ar' => 'رف كتب', 'bn' => 'বইয়ের তাক', 'hi' => 'बुकशेल्फ़'],
                'Wardrobe' => ['ar' => 'خزانة ملابس', 'bn' => 'আলমারি', 'hi' => 'अलमारी'],
                'Bed Frame' => ['ar' => 'إطار سرير', 'bn' => 'খাটের ফ্রেম', 'hi' => 'बेड फ्रेम'],
            ],
        ],
        'Kids & Toys' => [
            'locales' => ['ar' => 'الأطفال والألعاب', 'bn' => 'শিশু ও খেলনা', 'hi' => 'बच्चे और खिलौने'],
            'units' => ['pc', 'set'],
            'price' => [4, 160],
            'nouns' => [
                'Building Blocks' => ['ar' => 'مكعبات بناء', 'bn' => 'বিল্ডিং ব্লক', 'hi' => 'बिल्डिंग ब्लॉक्स'],
                'Teddy Bear' => ['ar' => 'دبدوب', 'bn' => 'টেডি বিয়ার', 'hi' => 'टेडी बियर'],
                'Baby Stroller' => ['ar' => 'عربة أطفال', 'bn' => 'বেবি স্ট্রলার', 'hi' => 'बेबी स्ट्रोलर'],
                'Puzzle' => ['ar' => 'أحجية', 'bn' => 'পাজল', 'hi' => 'पहेली'],
                'Toy Car' => ['ar' => 'سيارة لعبة', 'bn' => 'খেলনা গাড়ি', 'hi' => 'खिलौना कार'],
                'School Bag' => ['ar' => 'حقيبة مدرسية', 'bn' => 'স্কুল ব্যাগ', 'hi' => 'स्कूल बैग'],
            ],
        ],
        'Automotive' => [
            'locales' => ['ar' => 'السيارات', 'bn' => 'অটোমোটিভ', 'hi' => 'ऑटोमोटिव'],
            'units' => ['pc', 'ltr', 'set'],
            'price' => [5, 260],
            'nouns' => [
                'Car Charger' => ['ar' => 'شاحن سيارة', 'bn' => 'কার চার্জার', 'hi' => 'कार चार्जर'],
                'Seat Cover' => ['ar' => 'غطاء مقعد', 'bn' => 'সিট কভার', 'hi' => 'सीट कवर'],
                'Tyre Inflator' => ['ar' => 'منفاخ إطارات', 'bn' => 'টায়ার ইনফ্লেটর', 'hi' => 'टायर इन्फ्लेटर'],
                'Dash Camera' => ['ar' => 'كاميرا لوحة القيادة', 'bn' => 'ড্যাশ ক্যামেরা', 'hi' => 'डैश कैमरा'],
                'Motor Oil' => ['ar' => 'زيت محرك', 'bn' => 'মোটর অয়েল', 'hi' => 'मोटर ऑयल'],
                'Riding Helmet' => ['ar' => 'خوذة', 'bn' => 'হেলমেট', 'hi' => 'हेलमेट'],
            ],
        ],
        'Books & Software' => [
            'locales' => ['ar' => 'الكتب والبرمجيات', 'bn' => 'বই ও সফটওয়্যার', 'hi' => 'किताबें और सॉफ्टवेयर'],
            'units' => ['pc'],
            'price' => [2, 90],
            'nouns' => [
                'E-book' => ['ar' => 'كتاب إلكتروني', 'bn' => 'ই-বুক', 'hi' => 'ई-बुक'],
                'Notebook' => ['ar' => 'دفتر', 'bn' => 'নোটবুক', 'hi' => 'नोटबुक'],
                'Fountain Pen' => ['ar' => 'قلم حبر', 'bn' => 'ঝর্ণা কলম', 'hi' => 'फाउंटेन पेन'],
                'Planner' => ['ar' => 'مخطط', 'bn' => 'প্ল্যানার', 'hi' => 'प्लानर'],
                'Audiobook' => ['ar' => 'كتاب صوتي', 'bn' => 'অডিওবুক', 'hi' => 'ऑडियोबुक'],
                'Software License' => ['ar' => 'ترخيص برنامج', 'bn' => 'সফটওয়্যার লাইসেন্স', 'hi' => 'सॉफ्टवेयर लाइसेंस'],
            ],
        ],
    ];

    public const DIGITAL_DEPARTMENT = 'Books & Software';

    public const ADJECTIVES = [
        'Premium' => ['ar' => 'فاخر', 'bn' => 'প্রিমিয়াম', 'hi' => 'प्रीमियम'],
        'Wireless' => ['ar' => 'لاسلكي', 'bn' => 'ওয়্যারলেস', 'hi' => 'वायरलेस'],
        'Classic' => ['ar' => 'كلاسيكي', 'bn' => 'ক্লাসিক', 'hi' => 'क्लासिक'],
        'Portable' => ['ar' => 'محمول', 'bn' => 'পোর্টেবল', 'hi' => 'पोर्टेबल'],
        'Organic' => ['ar' => 'عضوي', 'bn' => 'অর্গানিক', 'hi' => 'ऑर्गेनिक'],
        'Smart' => ['ar' => 'ذكي', 'bn' => 'স্মার্ট', 'hi' => 'स्मार्ट'],
        'Compact' => ['ar' => 'مدمج', 'bn' => 'কমপ্যাক্ট', 'hi' => 'कॉम्पैक्ट'],
        'Deluxe' => ['ar' => 'ديلوكس', 'bn' => 'ডিলাক্স', 'hi' => 'डीलक्स'],
        'Eco' => ['ar' => 'صديق للبيئة', 'bn' => 'পরিবেশবান্ধব', 'hi' => 'इको'],
        'Ultra' => ['ar' => 'فائق', 'bn' => 'আল্ট্রা', 'hi' => 'अल्ट्रा'],
        'Lightweight' => ['ar' => 'خفيف', 'bn' => 'হালকা', 'hi' => 'हल्का'],
        'Waterproof' => ['ar' => 'مقاوم للماء', 'bn' => 'ওয়াটারপ্রুফ', 'hi' => 'वाटरप्रूफ'],
        'Handmade' => ['ar' => 'مصنوع يدويا', 'bn' => 'হাতে তৈরি', 'hi' => 'हस्तनिर्मित'],
        'Vintage' => ['ar' => 'عتيق', 'bn' => 'ভিনটেজ', 'hi' => 'विंटेज'],
        'Pro' => ['ar' => 'برو', 'bn' => 'প্রো', 'hi' => 'प्रो'],
        'Family Size' => ['ar' => 'حجم عائلي', 'bn' => 'ফ্যামিলি সাইজ', 'hi' => 'फैमिली साइज़'],
    ];

    public const CATEGORY_AUDIENCES = [
        '' => ['ar' => '', 'bn' => '', 'hi' => ''],
        'Men\'s' => ['ar' => 'رجالي', 'bn' => 'পুরুষদের', 'hi' => 'पुरुषों के'],
        'Women\'s' => ['ar' => 'نسائي', 'bn' => 'মহিলাদের', 'hi' => 'महिलाओं के'],
        'Kids\'' => ['ar' => 'أطفال', 'bn' => 'শিশুদের', 'hi' => 'बच्चों के'],
        'Premium' => ['ar' => 'فاخر', 'bn' => 'প্রিমিয়াম', 'hi' => 'प्रीमियम'],
        'Budget' => ['ar' => 'اقتصادي', 'bn' => 'বাজেট', 'hi' => 'बजट'],
        'Eco' => ['ar' => 'صديق للبيئة', 'bn' => 'পরিবেশবান্ধব', 'hi' => 'इको'],
        'Imported' => ['ar' => 'مستورد', 'bn' => 'আমদানিকৃত', 'hi' => 'आयातित'],
        'Local' => ['ar' => 'محلي', 'bn' => 'স্থানীয়', 'hi' => 'स्थानीय'],
        'Seasonal' => ['ar' => 'موسمي', 'bn' => 'মৌসুমি', 'hi' => 'मौसमी'],
        'Smart' => ['ar' => 'ذكي', 'bn' => 'স্মার্ট', 'hi' => 'स्मार्ट'],
        'Outdoor' => ['ar' => 'خارجي', 'bn' => 'আউটডোর', 'hi' => 'आउटडोर'],
    ];

    public const SUB_CATEGORY_GROUPS = [
        'Accessories' => ['ar' => 'إكسسوارات', 'bn' => 'আনুষঙ্গিক', 'hi' => 'सहायक उपकरण'],
        'Bundles' => ['ar' => 'باقات', 'bn' => 'বান্ডেল', 'hi' => 'बंडल'],
        'Refurbished' => ['ar' => 'مجدد', 'bn' => 'রিফার্বিশড', 'hi' => 'रिफर्बिश्ड'],
    ];

    public const SUB_SUB_CATEGORY_GROUPS = [
        'New Arrivals' => ['ar' => 'وصل حديثا', 'bn' => 'নতুন আগমন', 'hi' => 'नए आगमन'],
        'Best Sellers' => ['ar' => 'الأكثر مبيعا', 'bn' => 'সেরা বিক্রিত', 'hi' => 'बेस्ट सेलर'],
        'Gift Picks' => ['ar' => 'هدايا مختارة', 'bn' => 'উপহার বাছাই', 'hi' => 'उपहार चयन'],
        'Clearance' => ['ar' => 'تصفية', 'bn' => 'ক্লিয়ারেন্স', 'hi' => 'क्लीयरेंस'],
    ];

    public const BRAND_PREFIXES = ['Aero', 'Bolt', 'Crest', 'Dawn', 'Echo', 'Flux', 'Glow', 'Halo', 'Iris', 'Jade', 'Kite', 'Luna', 'Mako', 'Nova', 'Opal', 'Pixel', 'Quill', 'Rift', 'Sola', 'Terra', 'Ultra', 'Vela', 'Wave', 'Xeno', 'Yuki', 'Zest', 'Amber', 'Birch', 'Cobalt', 'Delta', 'Ember', 'Fable', 'Garnet', 'Harbor', 'Indigo', 'Jasper', 'Krypt', 'Lumen', 'Meadow', 'Nimbus', 'Orbit', 'Prism', 'Quartz', 'Raven', 'Saffron', 'Timber', 'Umber', 'Velvet', 'Willow', 'Zephyr'];

    public const BRAND_SUFFIXES = ['tech', 'ware', 'line', 'craft', 'nest', 'form', 'works', 'mark', 'field', 'point', 'gear', 'loom', 'smith', 'core', 'wood', 'stone', 'bay', 'leaf', 'peak', 'ridge', 'vale', 'wind', 'glow', 'spark', 'trail', 'port', 'shore', 'gate', 'brook', 'hill'];

    public const BRAND_TAILS = ['', ' Labs', ' & Co', ' Home'];

    public const FIRST_NAMES = ['Rahim', 'Karim', 'Fatima', 'Ayesha', 'Nusrat', 'Tanvir', 'Sadia', 'Imran', 'Farhan', 'Mehjabin', 'Arjun', 'Priya', 'Rohan', 'Ananya', 'Vikram', 'Sneha', 'Omar', 'Layla', 'Yusuf', 'Mariam', 'Ahmed', 'Noor', 'Hassan', 'Zainab', 'John', 'Emma', 'Liam', 'Olivia', 'Noah', 'Sophia', 'Lucas', 'Mia', 'Daniel', 'Chloe', 'Sakib', 'Mitu', 'Rafi', 'Tania', 'Nabil', 'Riya'];

    public const LAST_NAMES = ['Hossain', 'Rahman', 'Islam', 'Ahmed', 'Chowdhury', 'Khan', 'Sarkar', 'Das', 'Sharma', 'Patel', 'Gupta', 'Singh', 'Verma', 'Iyer', 'Al-Farsi', 'Haddad', 'Mansour', 'Nasser', 'Saleh', 'Karimi', 'Smith', 'Johnson', 'Brown', 'Taylor', 'Wilson', 'Martin', 'Clark', 'Lewis', 'Walker', 'Hall', 'Miah', 'Talukder', 'Bhuiyan', 'Mondal', 'Roy', 'Saha', 'Akter', 'Begum', 'Kabir', 'Uddin'];

    public const CITIES = [
        ['city' => 'Dhaka', 'country' => 'Bangladesh', 'zip' => '1207', 'latitude' => 23.81, 'longitude' => 90.41],
        ['city' => 'Chattogram', 'country' => 'Bangladesh', 'zip' => '4000', 'latitude' => 22.36, 'longitude' => 91.78],
        ['city' => 'Sylhet', 'country' => 'Bangladesh', 'zip' => '3100', 'latitude' => 24.89, 'longitude' => 91.87],
        ['city' => 'Khulna', 'country' => 'Bangladesh', 'zip' => '9000', 'latitude' => 22.84, 'longitude' => 89.54],
        ['city' => 'Rajshahi', 'country' => 'Bangladesh', 'zip' => '6000', 'latitude' => 24.37, 'longitude' => 88.6],
        ['city' => 'Mumbai', 'country' => 'India', 'zip' => '400001', 'latitude' => 19.08, 'longitude' => 72.88],
        ['city' => 'Delhi', 'country' => 'India', 'zip' => '110001', 'latitude' => 28.7, 'longitude' => 77.1],
        ['city' => 'Kolkata', 'country' => 'India', 'zip' => '700001', 'latitude' => 22.57, 'longitude' => 88.36],
        ['city' => 'Dubai', 'country' => 'United Arab Emirates', 'zip' => '00000', 'latitude' => 25.2, 'longitude' => 55.27],
        ['city' => 'Riyadh', 'country' => 'Saudi Arabia', 'zip' => '11564', 'latitude' => 24.71, 'longitude' => 46.68],
        ['city' => 'Cairo', 'country' => 'Egypt', 'zip' => '11511', 'latitude' => 30.04, 'longitude' => 31.24],
        ['city' => 'London', 'country' => 'United Kingdom', 'zip' => 'EC1A', 'latitude' => 51.51, 'longitude' => -0.13],
        ['city' => 'New York', 'country' => 'United States', 'zip' => '10001', 'latitude' => 40.71, 'longitude' => -74.01],
        ['city' => 'Kuala Lumpur', 'country' => 'Malaysia', 'zip' => '50000', 'latitude' => 3.14, 'longitude' => 101.69],
    ];

    public const STREETS = ['Road 12, Block C', 'Lake View Avenue', 'Station Road', 'Green Park Lane', 'Market Street', 'Airport Road', 'College Para', 'Sector 7', 'Old Town Square', 'Riverside Drive'];

    public const FEATURE_PHRASES = [
        'Built to last with carefully selected materials.',
        'Tested for everyday use and backed by a seller warranty.',
        'Lightweight and easy to carry anywhere.',
        'Ships in protective packaging within two working days.',
        'Ideal as a gift for friends and family.',
        'Energy efficient design that saves money over time.',
        'Easy to clean and simple to maintain.',
        'Available in several colours and sizes.',
    ];

    public const SEARCH_EXTRAS = ['cheap', 'best', 'offer', 'new', 'original', 'gift', 'combo', 'sale', 'free delivery', 'discount'];

    public const REVIEW_COMMENTS = [
        5 => ['Excellent quality, exactly as described.', 'Fast delivery and great packaging.', 'Love it, will buy again.'],
        4 => ['Good product for the price.', 'Works well, delivery took a little longer.', 'Nice quality, minor scratches on the box.'],
        3 => ['Average, does the job.', 'Okay product but the colour is slightly different.', 'Decent, expected a bit more.'],
        2 => ['Quality is lower than expected.', 'Size runs small, had to exchange.', 'Packaging was damaged.'],
        1 => ['Stopped working after a week.', 'Not as described.', 'Very disappointed with this purchase.'],
    ];

    public const REFUND_REASONS = ['Product arrived damaged.', 'Wrong size delivered.', 'Item does not match the description.', 'Received a different colour.', 'Product stopped working.'];

    public const CHAT_LINES = ['Is this item in stock?', 'Can you deliver by Friday?', 'Yes, it is available.', 'We ship within two days.', 'Do you have it in blue?', 'Please share the order number.', 'Thanks for your patience.', 'Can I get a discount on two pieces?', 'Your order is on the way.', 'Is cash on delivery available?'];

    public const TICKET_SUBJECTS = ['Order not received', 'Refund status', 'Payment failed but money deducted', 'Change delivery address', 'Account login problem', 'Wrong item delivered'];

    public const AI_PROMPTS = ['Show me wireless headphones under 50', 'Which smart watch has the best battery?', 'Find organic honey', 'Suggest a gift for a ten year old', 'Compare two laptops for students', 'Do you have running shoes in size 42?'];

    public static function departmentNames(): array
    {
        return array_keys(self::DEPARTMENTS);
    }

    public static function nounsOf(string $department): array
    {
        return array_keys(self::DEPARTMENTS[$department]['nouns']);
    }

    public static function translateNoun(string $department, string $noun, string $locale): string
    {
        return self::DEPARTMENTS[$department]['nouns'][$noun][$locale] ?? $noun;
    }

    public static function translateAdjective(string $adjective, string $locale): string
    {
        return self::ADJECTIVES[$adjective][$locale] ?? $adjective;
    }

    public static function translateDepartment(string $department, string $locale): string
    {
        return self::DEPARTMENTS[$department]['locales'][$locale] ?? $department;
    }
}
