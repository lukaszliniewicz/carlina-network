import { displayLocale } from './locale';

/**
 * Profile countries are stored as the English names in the Network's country list
 * (inc/profiles/data/countries.json); members read them in their own language.
 */
const CODES = new Map<string, string>([
    ['Afghanistan', 'AF'],
    ['Albania', 'AL'],
    ['Algeria', 'DZ'],
    ['Andorra', 'AD'],
    ['Angola', 'AO'],
    ['Antigua and Barbuda', 'AG'],
    ['Argentina', 'AR'],
    ['Armenia', 'AM'],
    ['Australia', 'AU'],
    ['Austria', 'AT'],
    ['Azerbaijan', 'AZ'],
    ['Bahamas', 'BS'],
    ['Bahrain', 'BH'],
    ['Bangladesh', 'BD'],
    ['Barbados', 'BB'],
    ['Belarus', 'BY'],
    ['Belgium', 'BE'],
    ['Belize', 'BZ'],
    ['Benin', 'BJ'],
    ['Bhutan', 'BT'],
    ['Bolivia', 'BO'],
    ['Bosnia and Herzegovina', 'BA'],
    ['Botswana', 'BW'],
    ['Brazil', 'BR'],
    ['Brunei', 'BN'],
    ['Bulgaria', 'BG'],
    ['Burkina Faso', 'BF'],
    ['Burundi', 'BI'],
    ['Cabo Verde', 'CV'],
    ['Cambodia', 'KH'],
    ['Cameroon', 'CM'],
    ['Canada', 'CA'],
    ['Central African Republic', 'CF'],
    ['Chad', 'TD'],
    ['Chile', 'CL'],
    ['China', 'CN'],
    ['Colombia', 'CO'],
    ['Comoros', 'KM'],
    ['Congo', 'CG'],
    ['Costa Rica', 'CR'],
    ['Croatia', 'HR'],
    ['Cuba', 'CU'],
    ['Cyprus', 'CY'],
    ['Czech Republic', 'CZ'],
    ['Democratic Republic of the Congo', 'CD'],
    ['Denmark', 'DK'],
    ['Djibouti', 'DJ'],
    ['Dominica', 'DM'],
    ['Dominican Republic', 'DO'],
    ['Ecuador', 'EC'],
    ['Egypt', 'EG'],
    ['El Salvador', 'SV'],
    ['Equatorial Guinea', 'GQ'],
    ['Eritrea', 'ER'],
    ['Estonia', 'EE'],
    ['Eswatini', 'SZ'],
    ['Ethiopia', 'ET'],
    ['Fiji', 'FJ'],
    ['Finland', 'FI'],
    ['France', 'FR'],
    ['Gabon', 'GA'],
    ['Gambia', 'GM'],
    ['Georgia', 'GE'],
    ['Germany', 'DE'],
    ['Ghana', 'GH'],
    ['Greece', 'GR'],
    ['Grenada', 'GD'],
    ['Guatemala', 'GT'],
    ['Guinea', 'GN'],
    ['Guinea-Bissau', 'GW'],
    ['Guyana', 'GY'],
    ['Haiti', 'HT'],
    ['Holy See', 'VA'],
    ['Honduras', 'HN'],
    ['Hungary', 'HU'],
    ['Iceland', 'IS'],
    ['India', 'IN'],
    ['Indonesia', 'ID'],
    ['Iran', 'IR'],
    ['Iraq', 'IQ'],
    ['Ireland', 'IE'],
    ['Israel', 'IL'],
    ['Italy', 'IT'],
    ['Jamaica', 'JM'],
    ['Japan', 'JP'],
    ['Jordan', 'JO'],
    ['Kazakhstan', 'KZ'],
    ['Kenya', 'KE'],
    ['Kiribati', 'KI'],
    ['Kuwait', 'KW'],
    ['Kyrgyzstan', 'KG'],
    ['Laos', 'LA'],
    ['Latvia', 'LV'],
    ['Lebanon', 'LB'],
    ['Lesotho', 'LS'],
    ['Liberia', 'LR'],
    ['Libya', 'LY'],
    ['Liechtenstein', 'LI'],
    ['Lithuania', 'LT'],
    ['Luxembourg', 'LU'],
    ['Madagascar', 'MG'],
    ['Malawi', 'MW'],
    ['Malaysia', 'MY'],
    ['Maldives', 'MV'],
    ['Mali', 'ML'],
    ['Malta', 'MT'],
    ['Marshall Islands', 'MH'],
    ['Mauritania', 'MR'],
    ['Mauritius', 'MU'],
    ['Mexico', 'MX'],
    ['Micronesia', 'FM'],
    ['Moldova', 'MD'],
    ['Monaco', 'MC'],
    ['Mongolia', 'MN'],
    ['Montenegro', 'ME'],
    ['Morocco', 'MA'],
    ['Mozambique', 'MZ'],
    ['Myanmar', 'MM'],
    ['Namibia', 'NA'],
    ['Nauru', 'NR'],
    ['Nepal', 'NP'],
    ['Netherlands', 'NL'],
    ['New Zealand', 'NZ'],
    ['Nicaragua', 'NI'],
    ['Niger', 'NE'],
    ['Nigeria', 'NG'],
    ['North Korea', 'KP'],
    ['North Macedonia', 'MK'],
    ['Norway', 'NO'],
    ['Oman', 'OM'],
    ['Pakistan', 'PK'],
    ['Palau', 'PW'],
    ['Palestine', 'PS'],
    ['Panama', 'PA'],
    ['Papua New Guinea', 'PG'],
    ['Paraguay', 'PY'],
    ['Peru', 'PE'],
    ['Philippines', 'PH'],
    ['Poland', 'PL'],
    ['Portugal', 'PT'],
    ['Qatar', 'QA'],
    ['Romania', 'RO'],
    ['Russia', 'RU'],
    ['Rwanda', 'RW'],
    ['Saint Kitts and Nevis', 'KN'],
    ['Saint Lucia', 'LC'],
    ['Saint Vincent and the Grenadines', 'VC'],
    ['Samoa', 'WS'],
    ['San Marino', 'SM'],
    ['Sao Tome and Principe', 'ST'],
    ['Saudi Arabia', 'SA'],
    ['Senegal', 'SN'],
    ['Serbia', 'RS'],
    ['Seychelles', 'SC'],
    ['Sierra Leone', 'SL'],
    ['Singapore', 'SG'],
    ['Slovakia', 'SK'],
    ['Slovenia', 'SI'],
    ['Solomon Islands', 'SB'],
    ['Somalia', 'SO'],
    ['South Africa', 'ZA'],
    ['South Korea', 'KR'],
    ['South Sudan', 'SS'],
    ['Spain', 'ES'],
    ['Sri Lanka', 'LK'],
    ['Sudan', 'SD'],
    ['Suriname', 'SR'],
    ['Sweden', 'SE'],
    ['Switzerland', 'CH'],
    ['Syria', 'SY'],
    ['Tajikistan', 'TJ'],
    ['Tanzania', 'TZ'],
    ['Thailand', 'TH'],
    ['Timor-Leste', 'TL'],
    ['Togo', 'TG'],
    ['Tonga', 'TO'],
    ['Trinidad and Tobago', 'TT'],
    ['Tunisia', 'TN'],
    ['Turkey', 'TR'],
    ['Turkmenistan', 'TM'],
    ['Tuvalu', 'TV'],
    ['Uganda', 'UG'],
    ['Ukraine', 'UA'],
    ['United Arab Emirates', 'AE'],
    ['United Kingdom', 'GB'],
    ['United States', 'US'],
    ['Uruguay', 'UY'],
    ['Uzbekistan', 'UZ'],
    ['Vanuatu', 'VU'],
    ['Venezuela', 'VE'],
    ['Vietnam', 'VN'],
    ['Yemen', 'YE'],
    ['Zambia', 'ZM'],
    ['Zimbabwe', 'ZW'],
]);

const formatters = new Map<string, Intl.DisplayNames | null>();

function regionNames(locale: string): Intl.DisplayNames | null {
    if (!formatters.has(locale)) {
        try {
            formatters.set(locale, new Intl.DisplayNames([locale], { type: 'region' }));
        } catch {
            formatters.set(locale, null);
        }
    }
    return formatters.get(locale) ?? null;
}

/** The ISO 3166 code of a stored country name or code, if known. */
export function countryCode(stored: string): string | undefined {
    const value = stored.trim();
    if (/^[A-Za-z]{2}$/.test(value)) return value.toUpperCase();
    return CODES.get(value);
}

/**
 * A stored country (English name or ISO code) in the display language. English pages keep a
 * stored name and only spell out a code; unknown values keep the stored text.
 */
export function countryName(stored: string): string {
    const value = stored.trim();
    const locale = displayLocale();
    if (!value) return value;
    if (/^en(?:-|$)/i.test(locale) && !/^[A-Za-z]{2}$/.test(value)) return value;
    const code = countryCode(value);
    if (!code) return value;
    try {
        return regionNames(locale)?.of(code) || value;
    } catch {
        return value;
    }
}

/** Options labelled in the display language and sorted by that label. */
export function localiseCountryOptions<T extends { label: string }>(options: T[]): T[] {
    const locale = displayLocale();
    if (/^en(?:-|$)/i.test(locale)) return options;
    const collator = new Intl.Collator(locale);
    return options
        .map((option) => ({ ...option, label: countryName(option.label) }))
        .sort((a, b) => collator.compare(a.label, b.label));
}
