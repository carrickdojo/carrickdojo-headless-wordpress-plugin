<?php
// The word lists session codes are made from.
//
//   member codes   a colour and an animal:  RED-FOX
//   mentor and screen codes   four ordinary words:  MAPLE-RIVER-LANTERN-ORBIT
//
// The words are short, easy to spell and read out, in capitals A to Z only, and
// kind. Nothing here is secret: a code's safety comes from the lock on guessing
// (see access.php) and from codes working for one night only.
//
// To add a word, add it to the right list. A list should only ever grow: a
// shorter list means fewer possible codes. Keep every word unique, and capitals
// A to Z only (code_normalise() in codes.php removes anything else).

declare(strict_types=1);

namespace DojoClub;

if (!defined('ABSPATH')) {
	exit;
}

const CODE_COLOURS = [
	'RED', 'BLUE', 'GREEN', 'YELLOW', 'ORANGE', 'PURPLE', 'PINK', 'BROWN',
	'BLACK', 'WHITE', 'GREY', 'GOLD', 'SILVER', 'TEAL', 'AMBER', 'LIME',
	'NAVY', 'CORAL', 'MINT', 'PLUM', 'RUBY', 'SAND', 'SKY', 'ROSE',
];

const CODE_ANIMALS = [
	'FOX', 'OTTER', 'BADGER', 'HARE', 'DEER', 'WREN', 'ROBIN', 'SWAN',
	'HERON', 'SEAL', 'WHALE', 'DOLPHIN', 'SALMON', 'TROUT', 'FROG', 'TOAD',
	'NEWT', 'BEE', 'MOTH', 'SNAIL', 'OWL', 'HAWK', 'EAGLE', 'PUFFIN',
	'GOOSE', 'DUCK', 'LARK', 'FINCH', 'STOAT', 'MOUSE', 'VOLE', 'SHREW',
	'HEDGEHOG', 'PONY', 'DONKEY', 'GOAT', 'SHEEP', 'COW', 'HEN', 'LAMB',
	'CALF', 'FOAL', 'KITTEN', 'PUPPY', 'PANDA', 'KOALA', 'TIGER', 'LION',
	'ZEBRA', 'GIRAFFE', 'MONKEY', 'PARROT', 'TOUCAN', 'PENGUIN', 'LLAMA', 'CAMEL',
	'TURTLE', 'GECKO', 'LIZARD', 'RABBIT', 'SQUIRREL', 'BEAVER', 'CRAB', 'LOBSTER',
];

const CODE_WORDS = [
	'APPLE', 'ARROW', 'BANJO', 'BASKET', 'BEACH', 'BELL', 'BERRY', 'BIKE',
	'BOAT', 'BOOK', 'BRIDGE', 'BROOK', 'BUBBLE', 'BUTTON', 'CABIN', 'CAKE',
	'CANDLE', 'CANOE', 'CARPET', 'CASTLE', 'CLOUD', 'CLOVER', 'COMET', 'COOKIE',
	'CORN', 'CRAYON', 'CRYSTAL', 'DAISY', 'DESK', 'DRUM', 'EMBER', 'ENGINE',
	'FARM', 'FEATHER', 'FIDDLE', 'FIELD', 'FLAG', 'FLUTE', 'FOREST', 'FOUNTAIN',
	'GARDEN', 'GATE', 'GLASS', 'GLOBE', 'GRAPE', 'GUITAR', 'HAMMER', 'HARBOUR',
	'HILL', 'HONEY', 'HORN', 'ISLAND', 'JACKET', 'JELLY', 'JUMPER', 'KETTLE',
	'KITE', 'LADDER', 'LAKE', 'LAMP', 'LANTERN', 'LEMON', 'MAGNET', 'MAPLE',
	'MARBLE', 'MEADOW', 'MELON', 'MIRROR', 'MOON', 'MOSS', 'MOUNTAIN', 'MUFFIN',
	'NEEDLE', 'NEST', 'NOODLE', 'OCEAN', 'ORBIT', 'ORCHARD', 'PAINT', 'PEBBLE',
	'PENCIL', 'PEPPER', 'PIANO', 'PILLOW', 'PLANET', 'POCKET', 'PUDDLE', 'QUILT',
	'RAINBOW', 'RIBBON', 'RIVER', 'ROCKET', 'SADDLE', 'SAILOR', 'SCARF', 'SHADOW',
	'SHELL', 'SPOON', 'STAR', 'STONE', 'STREAM', 'SUMMER', 'SUNSET', 'TABLE',
	'TEAPOT', 'TENT', 'THUNDER', 'TOWER', 'TRAIN', 'TULIP', 'TUNNEL', 'UMBRELLA',
	'VALLEY', 'VELVET', 'VIOLIN', 'WAGON', 'WALNUT', 'WATER', 'WHISTLE', 'WINDOW',
	'WINTER', 'WIZARD', 'YARN', 'ZIPPER', 'ANCHOR', 'BEACON', 'CIRCUS', 'JIGSAW',
];
