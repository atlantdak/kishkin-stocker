/**
 * Guesses the unit a new component is probably measured in from its name ("Rose oil" -> ml, "Gift box" -> pcs), so
 * the "Measured in" field starts on a sensible choice. Only a hint: the person can always change it.
 */

// Whole words, lower case, English and Russian. The first matching group wins; a name with no known word has no guess.
const WORDS = {
	ml: [
		'oil',
		'alcohol',
		'water',
		'perfume',
		'essence',
		'extract',
		'liquid',
		'juice',
		'milk',
		'syrup',
		'sauce',
		'vinegar',
		'ethanol',
		'fragrance',
		'масло',
		'спирт',
		'вода',
		'духи',
		'эссенция',
		'экстракт',
		'жидкость',
		'сок',
		'молоко',
		'сироп',
		'соус',
		'уксус',
		'аромат',
	],
	g: [
		'flour',
		'sugar',
		'salt',
		'wax',
		'powder',
		'butter',
		'honey',
		'clay',
		'мука',
		'сахар',
		'соль',
		'воск',
		'порошок',
		'масса',
		'мёд',
		'мед',
		'глина',
	],
	m: [
		'fabric',
		'thread',
		'ribbon',
		'tape',
		'rope',
		'cord',
		'lace',
		'ткань',
		'нить',
		'нитки',
		'лента',
		'верёвка',
		'веревка',
		'шнур',
		'кружево',
	],
	pcs: [
		'box',
		'bottle',
		'cap',
		'lid',
		'label',
		'sticker',
		'bag',
		'jar',
		'tube',
		'card',
		'button',
		'zipper',
		'pack',
		'packaging',
		'коробка',
		'флакон',
		'бутылка',
		'бутылочка',
		'крышка',
		'этикетка',
		'наклейка',
		'пакет',
		'банка',
		'пробирка',
		'открытка',
		'пуговица',
		'молния',
		'упаковка',
	],
};

/**
 * @param {string} name  Component name as typed.
 * @param {Array}  units Catalog from the boot payload; a guess is only returned when its unit is in it.
 * @return {string|null} A catalog unit code, or null when nothing in the name hints at one.
 */
export function guessUnit( name, units = [] ) {
	const words = String( name ?? '' )
		.toLowerCase()
		.split( /[^\p{L}\p{N}]+/u )
		.filter( Boolean );

	for ( const [ code, known ] of Object.entries( WORDS ) ) {
		if (
			words.some( ( word ) => known.includes( word ) ) &&
			( 0 === units.length ||
				units.some( ( unit ) => unit.code === code ) )
		) {
			return code;
		}
	}

	return null;
}
