/**
 * Swatches for color names as shops type them (Georgian, English, Russian). Unknown names get no swatch, only the name.
 */
const SWATCHES: [string[], string][] = [
    [['შავი', 'black', 'черный', 'чёрный'], '#1d1d1f'],
    [['თეთრი', 'white', 'белый'], '#f7f6f2'],
    [['წითელი', 'red', 'красный'], '#c8312f'],
    [['მუქი ლურჯი', 'navy', 'темно-синий'], '#1f2f55'],
    [['ცისფერი', 'light blue', 'sky', 'голубой'], '#8cc3e8'],
    [['ლურჯი', 'blue', 'синий'], '#2f5fae'],
    [['ყავისფერი', 'brown', 'коричневый'], '#7a4b2a'],
    [['ვარდისფერი', 'pink', 'розовый'], '#f0a7b8'],
    [['ბეჟი', 'ბეჟისფერი', 'beige', 'бежевый'], '#d9c3a5'],
    [['ნაცრისფერი', 'რუხი', 'gray', 'grey', 'серый'], '#9a9a9a'],
    [['ზეთისხილისფერი', 'ხაკი', 'olive', 'khaki', 'оливковый', 'хаки'], '#7b7d3a'],
    [['მწვანე', 'green', 'зеленый', 'зелёный'], '#3d7a4f'],
    [['კრემისფერი', 'cream', 'ivory', 'кремовый'], '#efe4cf'],
    [['ყვითელი', 'yellow', 'желтый', 'жёлтый'], '#f2c94c'],
    [['იისფერი', 'purple', 'violet', 'lilac', 'фиолетовый', 'сиреневый'], '#8a68b8'],
    [['ნარინჯისფერი', 'orange', 'оранжевый'], '#ee8a33'],
    [['ბორდო', 'ბორდოსფერი', 'burgundy', 'wine', 'бордовый'], '#6d1f2b'],
    [['ოქროსფერი', 'ოქრო', 'gold', 'золотой', 'золото'], '#c9a44c'],
    [['ვერცხლისფერი', 'ვერცხლი', 'silver', 'серебряный', 'серебро'], '#c0c3c7'],
];

export function swatch(name: string | null | undefined): string | null {
    const value = (name ?? '').trim().toLocaleLowerCase();

    if (value === '') {
        return null;
    }

    for (const [names, hex] of SWATCHES) {
        if (names.some((candidate) => value === candidate || value.includes(candidate))) {
            return hex;
        }
    }

    return null;
}

/** Sizes in the order people read them: XS → XXL, then numbers ascending, then the rest as typed. */
const LETTER_SIZES = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', '3XL', '4XL'];

export function sortSizes(sizes: string[]): string[] {
    const rank = (size: string): [number, number, string] => {
        const upper = size.trim().toUpperCase();
        const letter = LETTER_SIZES.indexOf(upper);

        if (letter >= 0) {
            return [0, letter, upper];
        }

        const number = Number.parseFloat(upper.replace(',', '.'));

        return Number.isFinite(number) ? [1, number, upper] : [2, 0, upper];
    };

    return [...sizes].sort((a, b) => {
        const [groupA, valueA, textA] = rank(a);
        const [groupB, valueB, textB] = rank(b);

        return groupA - groupB || valueA - valueB || textA.localeCompare(textB);
    });
}
