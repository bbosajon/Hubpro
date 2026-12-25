<?php

namespace App\Enums;

class LanguageList
{
    public const DIRECTION_LTR = 'ltr';

    public const DIRECTION_RTL = 'rtl';

    public const CODE_ALIASES = ['iw' => 'he', 'tl' => 'fil', 'jv' => 'jw'];

    public const LANGUAGES = [
        'ab' => ['name' => 'Abkhaz', 'native_name' => 'Аԥсуа', 'direction' => 'ltr', 'flag' => 'ge'],
        'ace' => ['name' => 'Acehnese', 'native_name' => 'Bahsa Acèh', 'direction' => 'ltr', 'flag' => 'id'],
        'ach' => ['name' => 'Acholi', 'native_name' => 'Acoli', 'direction' => 'ltr', 'flag' => 'ug'],
        'af' => ['name' => 'Afrikaans', 'native_name' => 'Afrikaans', 'direction' => 'ltr', 'flag' => 'za'],
        'sq' => ['name' => 'Albanian', 'native_name' => 'Shqip', 'direction' => 'ltr', 'flag' => 'al'],
        'alz' => ['name' => 'Alur', 'native_name' => 'Alur', 'direction' => 'ltr', 'flag' => 'ug'],
        'am' => ['name' => 'Amharic', 'native_name' => 'አማርኛ', 'direction' => 'ltr', 'flag' => 'et'],
        'ar' => ['name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'flag' => 'sa'],
        'hy' => ['name' => 'Armenian', 'native_name' => 'Հայերեն', 'direction' => 'ltr', 'flag' => 'am'],
        'as' => ['name' => 'Assamese', 'native_name' => 'অসমীয়া', 'direction' => 'ltr', 'flag' => 'in'],
        'awa' => ['name' => 'Awadhi', 'native_name' => 'अवधी', 'direction' => 'ltr', 'flag' => 'in'],
        'ay' => ['name' => 'Aymara', 'native_name' => 'Aymar aru', 'direction' => 'ltr', 'flag' => 'bo'],
        'az' => ['name' => 'Azerbaijani', 'native_name' => 'Azərbaycan', 'direction' => 'ltr', 'flag' => 'az'],
        'ban' => ['name' => 'Balinese', 'native_name' => 'Basa Bali', 'direction' => 'ltr', 'flag' => 'id'],
        'bm' => ['name' => 'Bambara', 'native_name' => 'Bamanankan', 'direction' => 'ltr', 'flag' => 'ml'],
        'ba' => ['name' => 'Bashkir', 'native_name' => 'Башҡорт', 'direction' => 'ltr', 'flag' => 'ru'],
        'eu' => ['name' => 'Basque', 'native_name' => 'Euskara', 'direction' => 'ltr', 'flag' => 'es'],
        'btx' => ['name' => 'Batak Karo', 'native_name' => 'Cakap Karo', 'direction' => 'ltr', 'flag' => 'id'],
        'bts' => ['name' => 'Batak Simalungun', 'native_name' => 'Sahap Simalungun', 'direction' => 'ltr', 'flag' => 'id'],
        'bbc' => ['name' => 'Batak Toba', 'native_name' => 'Hata Batak Toba', 'direction' => 'ltr', 'flag' => 'id'],
        'be' => ['name' => 'Belarusian', 'native_name' => 'Беларуская', 'direction' => 'ltr', 'flag' => 'by'],
        'bem' => ['name' => 'Bemba', 'native_name' => 'Ichibemba', 'direction' => 'ltr', 'flag' => 'zm'],
        'bn' => ['name' => 'Bengali', 'native_name' => 'বাংলা', 'direction' => 'ltr', 'flag' => 'bd'],
        'bew' => ['name' => 'Betawi', 'native_name' => 'Betawi', 'direction' => 'ltr', 'flag' => 'id'],
        'bho' => ['name' => 'Bhojpuri', 'native_name' => 'भोजपुरी', 'direction' => 'ltr', 'flag' => 'in'],
        'bik' => ['name' => 'Bikol', 'native_name' => 'Bikol', 'direction' => 'ltr', 'flag' => 'ph'],
        'bs' => ['name' => 'Bosnian', 'native_name' => 'Bosanski', 'direction' => 'ltr', 'flag' => 'ba'],
        'br' => ['name' => 'Breton', 'native_name' => 'Brezhoneg', 'direction' => 'ltr', 'flag' => 'fr'],
        'bg' => ['name' => 'Bulgarian', 'native_name' => 'Български', 'direction' => 'ltr', 'flag' => 'bg'],
        'bua' => ['name' => 'Buryat', 'native_name' => 'Буряад', 'direction' => 'ltr', 'flag' => 'ru'],
        'yue' => ['name' => 'Cantonese', 'native_name' => '粵語', 'direction' => 'ltr', 'flag' => 'hk'],
        'ca' => ['name' => 'Catalan', 'native_name' => 'Català', 'direction' => 'ltr', 'flag' => 'ad'],
        'ceb' => ['name' => 'Cebuano', 'native_name' => 'Cebuano', 'direction' => 'ltr', 'flag' => 'ph'],
        'ny' => ['name' => 'Chichewa (Nyanja)', 'native_name' => 'Chichewa', 'direction' => 'ltr', 'flag' => 'mw'],
        'zh-CN' => ['name' => 'Chinese (Simplified)', 'native_name' => '简体中文', 'direction' => 'ltr', 'flag' => 'cn'],
        'zh-TW' => ['name' => 'Chinese (Traditional)', 'native_name' => '繁體中文', 'direction' => 'ltr', 'flag' => 'tw'],
        'cv' => ['name' => 'Chuvash', 'native_name' => 'Чӑвашла', 'direction' => 'ltr', 'flag' => 'ru'],
        'co' => ['name' => 'Corsican', 'native_name' => 'Corsu', 'direction' => 'ltr', 'flag' => 'fr'],
        'crh' => ['name' => 'Crimean Tatar', 'native_name' => 'Qırımtatarca', 'direction' => 'ltr', 'flag' => 'ua'],
        'hr' => ['name' => 'Croatian', 'native_name' => 'Hrvatski', 'direction' => 'ltr', 'flag' => 'hr'],
        'cs' => ['name' => 'Czech', 'native_name' => 'Čeština', 'direction' => 'ltr', 'flag' => 'cz'],
        'da' => ['name' => 'Danish', 'native_name' => 'Dansk', 'direction' => 'ltr', 'flag' => 'dk'],
        'din' => ['name' => 'Dinka', 'native_name' => 'Thuɔŋjäŋ', 'direction' => 'ltr', 'flag' => 'ss'],
        'dv' => ['name' => 'Divehi', 'native_name' => 'ދިވެހި', 'direction' => 'rtl', 'flag' => 'mv'],
        'doi' => ['name' => 'Dogri', 'native_name' => 'डोगरी', 'direction' => 'ltr', 'flag' => 'in'],
        'dov' => ['name' => 'Dombe', 'native_name' => 'Dombe', 'direction' => 'ltr', 'flag' => 'zw'],
        'nl' => ['name' => 'Dutch', 'native_name' => 'Nederlands', 'direction' => 'ltr', 'flag' => 'nl'],
        'dz' => ['name' => 'Dzongkha', 'native_name' => 'རྫོང་ཁ', 'direction' => 'ltr', 'flag' => 'bt'],
        'en' => ['name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'flag' => 'gb'],
        'eo' => ['name' => 'Esperanto', 'native_name' => 'Esperanto', 'direction' => 'ltr', 'flag' => null],
        'et' => ['name' => 'Estonian', 'native_name' => 'Eesti', 'direction' => 'ltr', 'flag' => 'ee'],
        'ee' => ['name' => 'Ewe', 'native_name' => 'Eʋegbe', 'direction' => 'ltr', 'flag' => 'gh'],
        'fj' => ['name' => 'Fijian', 'native_name' => 'Vosa Vakaviti', 'direction' => 'ltr', 'flag' => 'fj'],
        'fil' => ['name' => 'Filipino (Tagalog)', 'native_name' => 'Filipino', 'direction' => 'ltr', 'flag' => 'ph'],
        'fi' => ['name' => 'Finnish', 'native_name' => 'Suomi', 'direction' => 'ltr', 'flag' => 'fi'],
        'fr' => ['name' => 'French', 'native_name' => 'Français', 'direction' => 'ltr', 'flag' => 'fr'],
        'fr-FR' => ['name' => 'French (France)', 'native_name' => 'Français (France)', 'direction' => 'ltr', 'flag' => 'fr'],
        'fr-CA' => ['name' => 'French (Canada)', 'native_name' => 'Français (Canada)', 'direction' => 'ltr', 'flag' => 'ca'],
        'fy' => ['name' => 'Frisian', 'native_name' => 'Frysk', 'direction' => 'ltr', 'flag' => 'nl'],
        'ff' => ['name' => 'Fulfulde', 'native_name' => 'Fulfulde', 'direction' => 'ltr', 'flag' => 'sn'],
        'gaa' => ['name' => 'Ga', 'native_name' => 'Gã', 'direction' => 'ltr', 'flag' => 'gh'],
        'gl' => ['name' => 'Galician', 'native_name' => 'Galego', 'direction' => 'ltr', 'flag' => 'es'],
        'lg' => ['name' => 'Ganda (Luganda)', 'native_name' => 'Luganda', 'direction' => 'ltr', 'flag' => 'ug'],
        'ka' => ['name' => 'Georgian', 'native_name' => 'ქართული', 'direction' => 'ltr', 'flag' => 'ge'],
        'de' => ['name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'flag' => 'de'],
        'el' => ['name' => 'Greek', 'native_name' => 'Ελληνικά', 'direction' => 'ltr', 'flag' => 'gr'],
        'gn' => ['name' => 'Guarani', 'native_name' => 'Avañe\'ẽ', 'direction' => 'ltr', 'flag' => 'py'],
        'gu' => ['name' => 'Gujarati', 'native_name' => 'ગુજરાતી', 'direction' => 'ltr', 'flag' => 'in'],
        'ht' => ['name' => 'Haitian Creole', 'native_name' => 'Kreyòl ayisyen', 'direction' => 'ltr', 'flag' => 'ht'],
        'cnh' => ['name' => 'Hakha Chin', 'native_name' => 'Lai', 'direction' => 'ltr', 'flag' => 'mm'],
        'ha' => ['name' => 'Hausa', 'native_name' => 'Hausa', 'direction' => 'ltr', 'flag' => 'ng'],
        'haw' => ['name' => 'Hawaiian', 'native_name' => 'ʻŌlelo Hawaiʻi', 'direction' => 'ltr', 'flag' => 'us'],
        'he' => ['name' => 'Hebrew', 'native_name' => 'עברית', 'direction' => 'rtl', 'flag' => 'il'],
        'hil' => ['name' => 'Hiligaynon', 'native_name' => 'Hiligaynon', 'direction' => 'ltr', 'flag' => 'ph'],
        'hi' => ['name' => 'Hindi', 'native_name' => 'हिन्दी', 'direction' => 'ltr', 'flag' => 'in'],
        'hmn' => ['name' => 'Hmong', 'native_name' => 'Hmoob', 'direction' => 'ltr', 'flag' => 'la'],
        'hu' => ['name' => 'Hungarian', 'native_name' => 'Magyar', 'direction' => 'ltr', 'flag' => 'hu'],
        'hrx' => ['name' => 'Hunsrik', 'native_name' => 'Hunsrik', 'direction' => 'ltr', 'flag' => 'br'],
        'is' => ['name' => 'Icelandic', 'native_name' => 'Íslenska', 'direction' => 'ltr', 'flag' => 'is'],
        'ig' => ['name' => 'Igbo', 'native_name' => 'Asụsụ Igbo', 'direction' => 'ltr', 'flag' => 'ng'],
        'ilo' => ['name' => 'Iloko', 'native_name' => 'Ilokano', 'direction' => 'ltr', 'flag' => 'ph'],
        'id' => ['name' => 'Indonesian', 'native_name' => 'Bahasa Indonesia', 'direction' => 'ltr', 'flag' => 'id'],
        'ga' => ['name' => 'Irish', 'native_name' => 'Gaeilge', 'direction' => 'ltr', 'flag' => 'ie'],
        'it' => ['name' => 'Italian', 'native_name' => 'Italiano', 'direction' => 'ltr', 'flag' => 'it'],
        'ja' => ['name' => 'Japanese', 'native_name' => '日本語', 'direction' => 'ltr', 'flag' => 'jp'],
        'jw' => ['name' => 'Javanese', 'native_name' => 'Basa Jawa', 'direction' => 'ltr', 'flag' => 'id'],
        'kn' => ['name' => 'Kannada', 'native_name' => 'ಕನ್ನಡ', 'direction' => 'ltr', 'flag' => 'in'],
        'pam' => ['name' => 'Kapampangan', 'native_name' => 'Kapampangan', 'direction' => 'ltr', 'flag' => 'ph'],
        'kk' => ['name' => 'Kazakh', 'native_name' => 'Қазақ тілі', 'direction' => 'ltr', 'flag' => 'kz'],
        'km' => ['name' => 'Khmer', 'native_name' => 'ខ្មែរ', 'direction' => 'ltr', 'flag' => 'kh'],
        'cgg' => ['name' => 'Kiga', 'native_name' => 'Rukiga', 'direction' => 'ltr', 'flag' => 'ug'],
        'rw' => ['name' => 'Kinyarwanda', 'native_name' => 'Ikinyarwanda', 'direction' => 'ltr', 'flag' => 'rw'],
        'ktu' => ['name' => 'Kituba', 'native_name' => 'Kituba', 'direction' => 'ltr', 'flag' => 'cd'],
        'gom' => ['name' => 'Konkani', 'native_name' => 'कोंकणी', 'direction' => 'ltr', 'flag' => 'in'],
        'ko' => ['name' => 'Korean', 'native_name' => '한국어', 'direction' => 'ltr', 'flag' => 'kr'],
        'kri' => ['name' => 'Krio', 'native_name' => 'Krio', 'direction' => 'ltr', 'flag' => 'sl'],
        'ku' => ['name' => 'Kurdish (Kurmanji)', 'native_name' => 'Kurdî', 'direction' => 'ltr', 'flag' => 'iq'],
        'ckb' => ['name' => 'Kurdish (Sorani)', 'native_name' => 'کوردی', 'direction' => 'rtl', 'flag' => 'iq'],
        'ky' => ['name' => 'Kyrgyz', 'native_name' => 'Кыргызча', 'direction' => 'ltr', 'flag' => 'kg'],
        'lo' => ['name' => 'Lao', 'native_name' => 'ລາວ', 'direction' => 'ltr', 'flag' => 'la'],
        'ltg' => ['name' => 'Latgalian', 'native_name' => 'Latgalīšu', 'direction' => 'ltr', 'flag' => 'lv'],
        'la' => ['name' => 'Latin', 'native_name' => 'Latina', 'direction' => 'ltr', 'flag' => 'va'],
        'lv' => ['name' => 'Latvian', 'native_name' => 'Latviešu', 'direction' => 'ltr', 'flag' => 'lv'],
        'lij' => ['name' => 'Ligurian', 'native_name' => 'Ligure', 'direction' => 'ltr', 'flag' => 'it'],
        'li' => ['name' => 'Limburgan', 'native_name' => 'Limburgs', 'direction' => 'ltr', 'flag' => 'nl'],
        'ln' => ['name' => 'Lingala', 'native_name' => 'Lingála', 'direction' => 'ltr', 'flag' => 'cd'],
        'lt' => ['name' => 'Lithuanian', 'native_name' => 'Lietuvių', 'direction' => 'ltr', 'flag' => 'lt'],
        'lmo' => ['name' => 'Lombard', 'native_name' => 'Lombard', 'direction' => 'ltr', 'flag' => 'it'],
        'luo' => ['name' => 'Luo', 'native_name' => 'Dholuo', 'direction' => 'ltr', 'flag' => 'ke'],
        'lb' => ['name' => 'Luxembourgish', 'native_name' => 'Lëtzebuergesch', 'direction' => 'ltr', 'flag' => 'lu'],
        'mk' => ['name' => 'Macedonian', 'native_name' => 'Македонски', 'direction' => 'ltr', 'flag' => 'mk'],
        'mai' => ['name' => 'Maithili', 'native_name' => 'मैथिली', 'direction' => 'ltr', 'flag' => 'in'],
        'mak' => ['name' => 'Makassar', 'native_name' => 'Basa Mangkasara', 'direction' => 'ltr', 'flag' => 'id'],
        'mg' => ['name' => 'Malagasy', 'native_name' => 'Malagasy', 'direction' => 'ltr', 'flag' => 'mg'],
        'ms' => ['name' => 'Malay', 'native_name' => 'Bahasa Melayu', 'direction' => 'ltr', 'flag' => 'my'],
        'ms-Arab' => ['name' => 'Malay (Jawi)', 'native_name' => 'بهاس ملايو', 'direction' => 'rtl', 'flag' => 'my'],
        'ml' => ['name' => 'Malayalam', 'native_name' => 'മലയാളം', 'direction' => 'ltr', 'flag' => 'in'],
        'mt' => ['name' => 'Maltese', 'native_name' => 'Malti', 'direction' => 'ltr', 'flag' => 'mt'],
        'mi' => ['name' => 'Maori', 'native_name' => 'Te Reo Māori', 'direction' => 'ltr', 'flag' => 'nz'],
        'mr' => ['name' => 'Marathi', 'native_name' => 'मराठी', 'direction' => 'ltr', 'flag' => 'in'],
        'chm' => ['name' => 'Meadow Mari', 'native_name' => 'Олык марий', 'direction' => 'ltr', 'flag' => 'ru'],
        'mni-Mtei' => ['name' => 'Meiteilon (Manipuri)', 'native_name' => 'ꯃꯤꯇꯩꯂꯣꯟ', 'direction' => 'ltr', 'flag' => 'in'],
        'min' => ['name' => 'Minang', 'native_name' => 'Baso Minang', 'direction' => 'ltr', 'flag' => 'id'],
        'lus' => ['name' => 'Mizo', 'native_name' => 'Mizo ṭawng', 'direction' => 'ltr', 'flag' => 'in'],
        'mn' => ['name' => 'Mongolian', 'native_name' => 'Монгол', 'direction' => 'ltr', 'flag' => 'mn'],
        'my' => ['name' => 'Myanmar (Burmese)', 'native_name' => 'မြန်မာ', 'direction' => 'ltr', 'flag' => 'mm'],
        'nr' => ['name' => 'Ndebele (South)', 'native_name' => 'isiNdebele', 'direction' => 'ltr', 'flag' => 'za'],
        'new' => ['name' => 'Nepalbhasa (Newari)', 'native_name' => 'नेपाल भाषा', 'direction' => 'ltr', 'flag' => 'np'],
        'ne' => ['name' => 'Nepali', 'native_name' => 'नेपाली', 'direction' => 'ltr', 'flag' => 'np'],
        'nso' => ['name' => 'Northern Sotho (Sepedi)', 'native_name' => 'Sesotho sa Leboa', 'direction' => 'ltr', 'flag' => 'za'],
        'no' => ['name' => 'Norwegian', 'native_name' => 'Norsk', 'direction' => 'ltr', 'flag' => 'no'],
        'nus' => ['name' => 'Nuer', 'native_name' => 'Thok Naath', 'direction' => 'ltr', 'flag' => 'ss'],
        'oc' => ['name' => 'Occitan', 'native_name' => 'Occitan', 'direction' => 'ltr', 'flag' => 'fr'],
        'or' => ['name' => 'Odia (Oriya)', 'native_name' => 'ଓଡ଼ିଆ', 'direction' => 'ltr', 'flag' => 'in'],
        'om' => ['name' => 'Oromo', 'native_name' => 'Afaan Oromoo', 'direction' => 'ltr', 'flag' => 'et'],
        'pag' => ['name' => 'Pangasinan', 'native_name' => 'Pangasinan', 'direction' => 'ltr', 'flag' => 'ph'],
        'pap' => ['name' => 'Papiamento', 'native_name' => 'Papiamentu', 'direction' => 'ltr', 'flag' => 'cw'],
        'ps' => ['name' => 'Pashto', 'native_name' => 'پښتو', 'direction' => 'rtl', 'flag' => 'af'],
        'fa' => ['name' => 'Persian', 'native_name' => 'فارسی', 'direction' => 'rtl', 'flag' => 'ir'],
        'pl' => ['name' => 'Polish', 'native_name' => 'Polski', 'direction' => 'ltr', 'flag' => 'pl'],
        'pt' => ['name' => 'Portuguese', 'native_name' => 'Português', 'direction' => 'ltr', 'flag' => 'pt'],
        'pt-PT' => ['name' => 'Portuguese (Portugal)', 'native_name' => 'Português (Portugal)', 'direction' => 'ltr', 'flag' => 'pt'],
        'pt-BR' => ['name' => 'Portuguese (Brazil)', 'native_name' => 'Português (Brasil)', 'direction' => 'ltr', 'flag' => 'br'],
        'pa' => ['name' => 'Punjabi', 'native_name' => 'ਪੰਜਾਬੀ', 'direction' => 'ltr', 'flag' => 'in'],
        'pa-Arab' => ['name' => 'Punjabi (Shahmukhi)', 'native_name' => 'پنجابی', 'direction' => 'rtl', 'flag' => 'pk'],
        'qu' => ['name' => 'Quechua', 'native_name' => 'Runa Simi', 'direction' => 'ltr', 'flag' => 'pe'],
        'rom' => ['name' => 'Romani', 'native_name' => 'Romani čhib', 'direction' => 'ltr', 'flag' => 'ro'],
        'ro' => ['name' => 'Romanian', 'native_name' => 'Română', 'direction' => 'ltr', 'flag' => 'ro'],
        'rn' => ['name' => 'Rundi', 'native_name' => 'Ikirundi', 'direction' => 'ltr', 'flag' => 'bi'],
        'ru' => ['name' => 'Russian', 'native_name' => 'Русский', 'direction' => 'ltr', 'flag' => 'ru'],
        'sm' => ['name' => 'Samoan', 'native_name' => 'Gagana Sāmoa', 'direction' => 'ltr', 'flag' => 'ws'],
        'sg' => ['name' => 'Sango', 'native_name' => 'Yângâ tî sängö', 'direction' => 'ltr', 'flag' => 'cf'],
        'sa' => ['name' => 'Sanskrit', 'native_name' => 'संस्कृतम्', 'direction' => 'ltr', 'flag' => 'in'],
        'gd' => ['name' => 'Scots Gaelic', 'native_name' => 'Gàidhlig', 'direction' => 'ltr', 'flag' => 'gb'],
        'sr' => ['name' => 'Serbian', 'native_name' => 'Српски', 'direction' => 'ltr', 'flag' => 'rs'],
        'st' => ['name' => 'Sesotho', 'native_name' => 'Sesotho', 'direction' => 'ltr', 'flag' => 'ls'],
        'crs' => ['name' => 'Seychellois Creole', 'native_name' => 'Kreol Seselwa', 'direction' => 'ltr', 'flag' => 'sc'],
        'shn' => ['name' => 'Shan', 'native_name' => 'လိၵ်ႈတႆး', 'direction' => 'ltr', 'flag' => 'mm'],
        'sn' => ['name' => 'Shona', 'native_name' => 'chiShona', 'direction' => 'ltr', 'flag' => 'zw'],
        'scn' => ['name' => 'Sicilian', 'native_name' => 'Sicilianu', 'direction' => 'ltr', 'flag' => 'it'],
        'szl' => ['name' => 'Silesian', 'native_name' => 'Ślōnski', 'direction' => 'ltr', 'flag' => 'pl'],
        'sd' => ['name' => 'Sindhi', 'native_name' => 'سنڌي', 'direction' => 'rtl', 'flag' => 'pk'],
        'si' => ['name' => 'Sinhala (Sinhalese)', 'native_name' => 'සිංහල', 'direction' => 'ltr', 'flag' => 'lk'],
        'sk' => ['name' => 'Slovak', 'native_name' => 'Slovenčina', 'direction' => 'ltr', 'flag' => 'sk'],
        'sl' => ['name' => 'Slovenian', 'native_name' => 'Slovenščina', 'direction' => 'ltr', 'flag' => 'si'],
        'so' => ['name' => 'Somali', 'native_name' => 'Soomaali', 'direction' => 'ltr', 'flag' => 'so'],
        'es' => ['name' => 'Spanish', 'native_name' => 'Español', 'direction' => 'ltr', 'flag' => 'es'],
        'su' => ['name' => 'Sundanese', 'native_name' => 'Basa Sunda', 'direction' => 'ltr', 'flag' => 'id'],
        'sw' => ['name' => 'Swahili', 'native_name' => 'Kiswahili', 'direction' => 'ltr', 'flag' => 'tz'],
        'ss' => ['name' => 'Swati', 'native_name' => 'SiSwati', 'direction' => 'ltr', 'flag' => 'sz'],
        'sv' => ['name' => 'Swedish', 'native_name' => 'Svenska', 'direction' => 'ltr', 'flag' => 'se'],
        'tg' => ['name' => 'Tajik', 'native_name' => 'Тоҷикӣ', 'direction' => 'ltr', 'flag' => 'tj'],
        'ta' => ['name' => 'Tamil', 'native_name' => 'தமிழ்', 'direction' => 'ltr', 'flag' => 'in'],
        'tt' => ['name' => 'Tatar', 'native_name' => 'Татар', 'direction' => 'ltr', 'flag' => 'ru'],
        'te' => ['name' => 'Telugu', 'native_name' => 'తెలుగు', 'direction' => 'ltr', 'flag' => 'in'],
        'tet' => ['name' => 'Tetum', 'native_name' => 'Tetun', 'direction' => 'ltr', 'flag' => 'tl'],
        'th' => ['name' => 'Thai', 'native_name' => 'ไทย', 'direction' => 'ltr', 'flag' => 'th'],
        'ti' => ['name' => 'Tigrinya', 'native_name' => 'ትግርኛ', 'direction' => 'ltr', 'flag' => 'er'],
        'ts' => ['name' => 'Tsonga', 'native_name' => 'Xitsonga', 'direction' => 'ltr', 'flag' => 'za'],
        'tn' => ['name' => 'Tswana', 'native_name' => 'Setswana', 'direction' => 'ltr', 'flag' => 'bw'],
        'tr' => ['name' => 'Turkish', 'native_name' => 'Türkçe', 'direction' => 'ltr', 'flag' => 'tr'],
        'tk' => ['name' => 'Turkmen', 'native_name' => 'Türkmençe', 'direction' => 'ltr', 'flag' => 'tm'],
        'ak' => ['name' => 'Twi (Akan)', 'native_name' => 'Twi', 'direction' => 'ltr', 'flag' => 'gh'],
        'uk' => ['name' => 'Ukrainian', 'native_name' => 'Українська', 'direction' => 'ltr', 'flag' => 'ua'],
        'ur' => ['name' => 'Urdu', 'native_name' => 'اردو', 'direction' => 'rtl', 'flag' => 'pk'],
        'ug' => ['name' => 'Uyghur', 'native_name' => 'ئۇيغۇرچە', 'direction' => 'rtl', 'flag' => 'cn'],
        'uz' => ['name' => 'Uzbek', 'native_name' => 'Oʻzbekcha', 'direction' => 'ltr', 'flag' => 'uz'],
        'vi' => ['name' => 'Vietnamese', 'native_name' => 'Tiếng Việt', 'direction' => 'ltr', 'flag' => 'vn'],
        'cy' => ['name' => 'Welsh', 'native_name' => 'Cymraeg', 'direction' => 'ltr', 'flag' => 'gb'],
        'xh' => ['name' => 'Xhosa', 'native_name' => 'isiXhosa', 'direction' => 'ltr', 'flag' => 'za'],
        'yi' => ['name' => 'Yiddish', 'native_name' => 'ייִדיש', 'direction' => 'rtl', 'flag' => 'il'],
        'yo' => ['name' => 'Yoruba', 'native_name' => 'Yorùbá', 'direction' => 'ltr', 'flag' => 'ng'],
        'yua' => ['name' => 'Yucatec Maya', 'native_name' => 'Maaya t\'aan', 'direction' => 'ltr', 'flag' => 'mx'],
        'zu' => ['name' => 'Zulu', 'native_name' => 'isiZulu', 'direction' => 'ltr', 'flag' => 'za'],
    ];

    public static function all(): array
    {
        return self::LANGUAGES;
    }

    public static function codes(): array
    {
        return array_keys(self::LANGUAGES);
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::LANGUAGES[self::canonical(code: $code)]);
    }

    public static function find(?string $code): ?array
    {
        if ($code === null) {
            return null;
        }

        $canonical = self::canonical(code: $code);
        $language = self::LANGUAGES[$canonical] ?? null;

        return $language === null ? null : ['code' => $canonical, ...$language];
    }

    public static function canonical(string $code): string
    {
        $trimmed = trim($code);

        if (isset(self::LANGUAGES[$trimmed])) {
            return $trimmed;
        }

        if (isset(self::CODE_ALIASES[strtolower($trimmed)])) {
            return self::CODE_ALIASES[strtolower($trimmed)];
        }

        foreach (array_keys(self::LANGUAGES) as $known) {
            if (strcasecmp($known, $trimmed) === 0) {
                return $known;
            }
        }

        return $trimmed;
    }

    public static function isRtl(?string $code): bool
    {
        return (self::find(code: $code)['direction'] ?? self::DIRECTION_LTR) === self::DIRECTION_RTL;
    }

    public static function flagCountry(?string $code): ?string
    {
        return self::find(code: $code)['flag'] ?? null;
    }

    public static function findByName(string $name): ?string
    {
        $needle = mb_strtolower(trim(preg_replace('/\s*\([^)]*\)/u', '', $name)));

        if ($needle === '') {
            return null;
        }

        foreach (self::LANGUAGES as $code => $language) {
            $names = [
                mb_strtolower($language['name']),
                mb_strtolower($language['native_name']),
                mb_strtolower(trim(preg_replace('/\s*\([^)]*\)/u', '', $language['name']))),
            ];

            if (in_array($needle, $names, true)) {
                return $code;
            }
        }

        return self::NAME_SYNONYMS[$needle] ?? null;
    }

    private const NAME_SYNONYMS = [
        'bangla' => 'bn',
        'bangali' => 'bn',
        'farsi' => 'fa',
        'chinese' => 'zh-CN',
        'mandarin' => 'zh-CN',
        'burmese' => 'my',
        'tagalog' => 'fil',
        'sinhalese' => 'si',
        'oriya' => 'or',
        'manipuri' => 'mni-Mtei',
        'nyanja' => 'ny',
        'luganda' => 'lg',
        'sepedi' => 'nso',
        'akan' => 'ak',
        'newari' => 'new',
        'kurmanji' => 'ku',
        'sorani' => 'ckb',
        'brazilian portuguese' => 'pt-BR',
        'dhivehi' => 'dv',
        'maldivian' => 'dv',
        'scottish gaelic' => 'gd',
    ];
}
