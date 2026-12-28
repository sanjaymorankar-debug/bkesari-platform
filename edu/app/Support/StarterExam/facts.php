<?php

/**
 * Written facts behind the starter papers (science, English, general
 * knowledge). Kept to facts that do not change from year to year.
 *
 * `pairs`: each row is thing => answer, or thing => [answer, wrong, wrong, wrong]
 * where the wrong options have to be chosen by hand. `reverse` asks the row the
 * other way round, and is only given where that has one answer; `~%s` there puts
 * the word in small letters, as it would read mid-sentence.
 * `groups`: members and non-members of a group, for "which of these" questions.
 */
return [
    'pairs' => [
        // ---- Science ----------------------------------------------------
        ['Science', 4, 5, 'What is the young one of a %s called?', 'an animal and its young one', null, [
            'cow' => 'Calf', 'dog' => 'Puppy', 'cat' => 'Kitten', 'horse' => 'Foal', 'sheep' => 'Lamb',
            'goat' => 'Kid', 'lion' => 'Cub', 'duck' => 'Duckling', 'frog' => 'Tadpole', 'hen' => 'Chick',
            'kangaroo' => 'Joey', 'deer' => 'Fawn', 'swan' => 'Cygnet',
        ]],
        ['Science', 4, 5, 'What is the home of a %s called?', 'an animal and its home', null, [
            'bee' => 'Hive', 'spider' => 'Web', 'lion' => 'Den', 'horse' => 'Stable', 'pet dog' => 'Kennel',
            'rabbit' => 'Burrow', 'bird' => 'Nest', 'pig' => 'Sty',
        ]],
        ['Science', 4, 6, 'What is the main job of the %s?', 'a body part and its main job', 'Which body part does this job: %s?', [
            'heart' => 'Pumping blood around the body', 'lungs' => 'Taking in oxygen from the air',
            'stomach' => 'Churning and starting to digest food', 'brain' => 'Controlling the whole body',
            'kidneys' => 'Removing waste from the blood as urine', 'eyes' => 'Sensing light, so that we can see',
            'ears' => 'Sensing sound, so that we can hear', 'tongue' => 'Sensing the taste of food',
            'nose' => 'Sensing smells', 'skin' => 'Sensing touch, heat and cold',
        ]],
        ['Science', 4, 8, 'Which planet is described here: %s?', 'a description and a planet', null, [
            'the planet nearest to the Sun' => 'Mercury', 'the hottest planet' => 'Venus',
            'the planet known as the Red Planet' => 'Mars', 'the largest planet' => 'Jupiter',
            'the planet famous for its bright, wide rings' => 'Saturn', 'the planet farthest from the Sun' => 'Neptune',
            'the planet that spins tipped over on its side' => 'Uranus', 'the only planet known to support life' => 'Earth',
        ]],
        ['Science', 4, 6, 'What is the main job of the %s of a plant?', 'a plant part and its main job', 'Which part of a plant does this job: %s?', [
            'root' => 'Takes in water from the soil', 'stem' => 'Carries water up to the leaves',
            'leaf' => 'Makes food using sunlight', 'flower' => 'Helps the plant make seeds',
            'fruit' => 'Protects the seeds inside it', 'seed' => 'Grows into a new plant',
        ]],
        ['Science', 4, 6, 'Where do we get %s from?', 'a material and its source', null, [
            'wool' => 'The fleece of sheep', 'silk' => 'Silkworm', 'honey' => 'Bees', 'jute fibre' => 'The jute plant',
            'natural rubber' => 'The latex of a tree', 'paper' => 'Wood pulp', 'leather' => 'Animal hide',
            'glass' => 'Sand', 'most plastic' => 'Petroleum',
        ]],
        ['Science', 4, 8, 'What do we call the change from %s?', 'a change of state and its name', null, [
            'solid to liquid' => 'Melting', 'liquid to gas' => 'Evaporation', 'gas to liquid' => 'Condensation',
            'liquid to solid' => 'Freezing', 'solid directly to gas' => 'Sublimation',
        ]],
        ['Science', 5, 9, 'Which instrument is used to measure %s?', 'a quantity and the instrument that measures it', 'What does this instrument measure: ~%s?', [
            'temperature' => 'Thermometer', 'air pressure' => 'Barometer', 'the shaking of an earthquake' => 'Seismograph',
            'wind speed' => 'Anemometer', 'rainfall' => 'Rain gauge', 'blood pressure' => 'Sphygmomanometer',
            'electric current' => 'Ammeter', 'the distance travelled by a car' => 'Odometer',
            'the speed of a car' => 'Speedometer', 'the density of a liquid' => 'Hydrometer',
        ]],
        ['Science', 5, 9, 'Which condition is caused by a lack of %s?', 'a nutrient and the condition its lack causes', 'A lack of which nutrient causes ~%s?', [
            'vitamin A' => 'Night blindness', 'vitamin B1' => 'Beriberi', 'vitamin C' => 'Scurvy',
            'vitamin D' => 'Rickets', 'iodine' => 'Goitre', 'iron' => 'Anaemia', 'protein' => 'Kwashiorkor',
        ]],
        ['Science', 6, 10, 'What is the SI unit of %s?', 'a quantity and its SI unit', 'Which quantity has the SI unit ~%s?', [
            'length' => 'Metre', 'mass' => 'Kilogram', 'time' => 'Second', 'temperature' => 'Kelvin',
            'electric current' => 'Ampere', 'force' => 'Newton', 'energy' => 'Joule', 'power' => 'Watt',
            'pressure' => 'Pascal', 'frequency' => 'Hertz', 'luminous intensity' => 'Candela', 'amount of substance' => 'Mole',
        ]],
        ['Science', 6, 10, 'Which acid is found in %s?', 'a source and the acid found in it', null, [
            'lemons' => 'Citric acid', 'vinegar' => 'Acetic acid', 'curd' => 'Lactic acid', 'tamarind' => 'Tartaric acid',
            'an ant\'s sting' => 'Formic acid', 'the human stomach' => 'Hydrochloric acid', 'spinach' => 'Oxalic acid',
        ]],
        ['Science', 6, 9, 'How does %s usually spread?', 'a disease and how it usually spreads', null, [
            'malaria' => 'Bite of a female Anopheles mosquito', 'dengue' => 'Bite of an Aedes mosquito',
            'cholera' => 'Contaminated water or food', 'rabies' => 'Bite of an infected animal such as a dog',
            'tuberculosis' => 'Droplets in the air when a patient coughs',
        ]],
        ['Science', 6, 12, 'Who is known for %s?', 'a discovery and the scientist known for it', 'What is %s best known for?', [
            'the law of universal gravitation' => 'Isaac Newton', 'discovering penicillin' => 'Alexander Fleming',
            'the theory of relativity' => 'Albert Einstein', 'discovering radium with Pierre Curie' => 'Marie Curie',
            'the theory of evolution by natural selection' => 'Charles Darwin', 'discovering the electron' => 'J. J. Thomson',
            'discovering the neutron' => 'James Chadwick', 'discovering the atomic nucleus' => 'Ernest Rutherford',
            'an early periodic table of the elements' => 'Dmitri Mendeleev', 'the first smallpox vaccine' => 'Edward Jenner',
            'discovering X-rays' => 'Wilhelm Röntgen', 'the laws of inheritance, from work on pea plants' => 'Gregor Mendel',
            'an effect in the scattering of light, for which he won the 1930 Nobel Prize' => 'C. V. Raman',
        ]],
        ['Science', 7, 10, 'What is the chemical symbol of %s?', 'an element and its symbol', 'Which element has the symbol %s?', [
            'hydrogen' => 'H', 'carbon' => 'C', 'nitrogen' => 'N', 'sodium' => 'Na', 'potassium' => 'K', 'iron' => 'Fe',
            'copper' => 'Cu', 'silver' => 'Ag', 'gold' => 'Au', 'zinc' => 'Zn', 'calcium' => 'Ca', 'magnesium' => 'Mg',
            'aluminium' => 'Al', 'lead' => 'Pb', 'mercury' => 'Hg', 'tin' => 'Sn', 'chlorine' => 'Cl', 'phosphorus' => 'P',
        ]],
        ['Science', 8, 11, 'What is the chemical formula of %s?', 'a substance and its formula', 'Which substance has the formula %s?', [
            'carbon dioxide' => 'CO₂', 'common salt' => 'NaCl', 'methane' => 'CH₄', 'ammonia' => 'NH₃',
            'sulphuric acid' => 'H₂SO₄', 'nitric acid' => 'HNO₃', 'caustic soda' => 'NaOH', 'baking soda' => 'NaHCO₃',
            'quicklime' => 'CaO', 'slaked lime' => 'Ca(OH)₂', 'limestone' => 'CaCO₃', 'glucose' => 'C₆H₁₂O₆', 'ethanol' => 'C₂H₅OH',
        ]],
        ['Science', 8, 12, 'What is the main job of the %s in a cell?', 'a cell part and its main job', 'Which part of a cell does this job: %s?', [
            'mitochondrion' => 'Releases energy from food', 'chloroplast' => 'Carries out photosynthesis',
            'ribosome' => 'Builds proteins', 'nucleus' => 'Holds the DNA and controls the cell',
            'Golgi apparatus' => 'Packages and sends out materials', 'lysosome' => 'Breaks down waste material',
            'cell membrane' => 'Controls what enters and leaves the cell',
        ]],
        ['Science', 8, 12, 'What is %s mainly made of?', 'an alloy and its main metals', 'Which alloy is mainly made of ~%s?', [
            'brass' => 'Copper and zinc', 'bronze' => 'Copper and tin', 'traditional solder' => 'Lead and tin',
            'stainless steel' => 'Iron, chromium and nickel',
        ]],
        ['Science', 9, 12, 'Which organism causes %s?', 'a disease and the organism that causes it', 'Which disease is caused by %s?', [
            'malaria' => 'Plasmodium', 'tuberculosis' => 'Mycobacterium tuberculosis', 'cholera' => 'Vibrio cholerae',
            'typhoid' => 'Salmonella Typhi', 'AIDS' => 'HIV', 'amoebic dysentery' => 'Entamoeba histolytica', 'COVID-19' => 'SARS-CoV-2',
        ]],
        ['Science', 9, 12, 'Which formula gives %s?', 'a quantity and its formula', null, [
            'force' => 'mass × acceleration', 'work done along the force' => 'force × displacement', 'power' => 'work ÷ time',
            'momentum' => 'mass × velocity', 'pressure' => 'force ÷ area', 'density' => 'mass ÷ volume',
            'potential difference across a resistor' => 'current × resistance', 'kinetic energy' => '½ × mass × speed²',
            'the speed of a wave' => 'frequency × wavelength',
        ]],
        ['Science', 9, 12, 'What is the atomic number of %s?', 'an element and its atomic number', 'Which element has the atomic number %s?', [
            'hydrogen' => '1', 'helium' => '2', 'carbon' => '6', 'nitrogen' => '7', 'oxygen' => '8', 'sodium' => '11',
            'magnesium' => '12', 'aluminium' => '13', 'silicon' => '14', 'chlorine' => '17', 'calcium' => '20', 'iron' => '26', 'copper' => '29',
        ]],
        ['Science', 9, 12, 'To which phylum does the %s belong?', 'an animal and its phylum', null, [
            'earthworm' => 'Annelida', 'cockroach' => 'Arthropoda', 'starfish' => 'Echinodermata', 'jellyfish' => 'Cnidaria',
            'octopus' => 'Mollusca', 'tapeworm' => 'Platyhelminthes', 'frog' => 'Chordata',
        ]],
        ['Science', 10, 12, 'Which hormone is made by the %s?', 'a gland and a hormone it makes', 'Which gland makes ~%s?', [
            'pancreas' => 'Insulin', 'thyroid gland' => 'Thyroxine', 'adrenal glands' => 'Adrenaline',
            'pituitary gland' => 'Growth hormone', 'pineal gland' => 'Melatonin',
        ]],
        ['Science', 10, 12, 'Which of these is an ore of %s?', 'a metal and its ore', 'Which metal is obtained from the ore ~%s?', [
            'aluminium' => 'Bauxite', 'iron' => 'Haematite', 'zinc' => 'Zinc blende', 'mercury' => 'Cinnabar',
            'lead' => 'Galena', 'uranium' => 'Pitchblende', 'tin' => 'Cassiterite',
        ]],
        ['Science', 10, 12, 'What is the SI unit of %s?', 'a quantity and its SI unit', 'Which quantity has the SI unit ~%s?', [
            'capacitance' => 'Farad', 'inductance' => 'Henry', 'magnetic flux' => 'Weber', 'magnetic flux density' => 'Tesla',
            'electrical resistance' => 'Ohm', 'electric charge' => 'Coulomb', 'radioactivity' => 'Becquerel', 'electric potential' => 'Volt',
        ]],
        ['Science', 11, 12, 'What is the dimensional formula of %s?', 'a quantity and its dimensional formula', null, [
            'force' => '[M L T⁻²]', 'energy' => '[M L² T⁻²]', 'power' => '[M L² T⁻³]', 'pressure' => '[M L⁻¹ T⁻²]',
            'momentum' => '[M L T⁻¹]', 'acceleration' => '[L T⁻²]', 'the gravitational constant G' => '[M⁻¹ L³ T⁻²]',
            'Planck\'s constant' => '[M L² T⁻¹]', 'surface tension' => '[M T⁻²]',
        ]],
        ['Science', 11, 12, 'What is the IUPAC name of %s?', 'a common name and an IUPAC name', 'What is the common name of ~%s?', [
            'acetic acid' => 'Ethanoic acid', 'formic acid' => 'Methanoic acid', 'acetone' => 'Propanone',
            'formaldehyde' => 'Methanal', 'acetylene' => 'Ethyne', 'ethylene' => 'Ethene', 'chloroform' => 'Trichloromethane',
            'toluene' => 'Methylbenzene',
        ]],

        // ---- English ----------------------------------------------------
        ['English', 4, 6, 'Which word means the opposite of "%s"?', 'a word and its opposite', null, [
            'hot' => 'cold', 'happy' => 'sad', 'early' => 'late', 'strong' => 'weak', 'brave' => 'cowardly', 'ancient' => 'modern',
            'arrive' => 'depart', 'cheap' => 'expensive', 'smooth' => 'rough', 'full' => 'empty', 'victory' => 'defeat',
        ]],
        ['English', 4, 6, 'Which word means the same as "%s"?', 'a word and its synonym', null, [
            'begin' => 'start', 'large' => 'big', 'quick' => 'fast', 'rich' => 'wealthy', 'silent' => 'quiet', 'bold' => 'courageous',
            'help' => 'assist', 'gift' => 'present', 'enemy' => 'foe', 'lucky' => 'fortunate', 'error' => 'mistake',
        ]],
        ['English', 4, 6, 'What is the plural of "%s"?', 'a singular and its plural', null, [
            'child' => ['children', 'childs', 'childrens', 'childes'], 'mouse (the animal)' => ['mice', 'mouses', 'mices', 'mouse'],
            'tooth' => ['teeth', 'tooths', 'toothes', 'teeths'], 'leaf' => ['leaves', 'leafs', 'leafes', 'leavs'],
            'knife' => ['knives', 'knifes', 'knifs', 'knivs'], 'baby' => ['babies', 'babys', 'babyes', 'babes'],
            'woman' => ['women', 'womans', 'womens', 'womanes'], 'sheep' => ['sheep', 'sheeps', 'sheepes', 'shoop'],
        ]],
        ['English', 4, 7, 'What is the past tense of "%s"?', 'a verb and its past tense', null, [
            'go' => ['went', 'goed', 'gone', 'wented'], 'eat' => ['ate', 'eated', 'eaten', 'ated'], 'write' => ['wrote', 'writed', 'written', 'wroted'],
            'bring' => ['brought', 'bringed', 'brang', 'broughted'], 'swim' => ['swam', 'swimmed', 'swum', 'swammed'],
            'teach' => ['taught', 'teached', 'taughted', 'teacht'], 'catch' => ['caught', 'catched', 'caughted', 'cought'],
        ]],
        ['English', 4, 7, 'What do we call a group of %s?', 'things and the word for a group of them', null, [
            'lions' => 'Pride', 'bees' => 'Swarm', 'wolves' => 'Pack', 'fish' => 'School', 'ships' => 'Fleet',
            'cattle' => 'Herd', 'flowers tied together' => 'Bouquet',
        ]],
        ['English', 4, 8, 'What part of speech is the word "%s"?', 'a word and its part of speech', null, [
            'quickly' => 'Adverb', 'beautiful' => 'Adjective', 'honesty' => 'Noun', 'they' => 'Pronoun', 'eat' => 'Verb', 'hurrah' => 'Interjection',
        ]],
        ['English', 4, 8, 'Choose the right word for the blank: %s', 'a sentence and the word that fills it', null, [
            'She is good ___ mathematics.' => ['at', 'on', 'of', 'by'], 'I am afraid ___ snakes.' => ['of', 'at', 'on', 'to'],
            'He has been ill ___ Monday.' => ['since', 'for', 'at', 'of'], 'The train leaves ___ 6 o\'clock.' => ['at', 'in', 'on', 'of'],
            'She was born ___ 2015.' => ['in', 'on', 'at', 'to'], 'He is interested ___ music.' => ['in', 'at', 'on', 'for'],
            'They have lived here ___ ten years.' => ['for', 'since', 'from', 'by'],
        ]],
        ['English', 7, 9, 'Which word means the same as "%s"?', 'a word and its synonym', null, [
            'abundant' => 'plentiful', 'diligent' => 'hardworking', 'candid' => 'frank', 'vacant' => 'empty', 'rapid' => 'swift',
            'reluctant' => 'unwilling', 'genuine' => 'authentic', 'obstinate' => 'stubborn', 'commence' => 'begin', 'conceal' => 'hide', 'fragile' => 'delicate',
        ]],
        ['English', 7, 9, 'Which word means the opposite of "%s"?', 'a word and its opposite', null, [
            'transparent' => 'opaque', 'expand' => 'contract', 'optimistic' => 'pessimistic', 'permanent' => 'temporary',
            'artificial' => 'natural', 'ascend' => 'descend', 'generous' => 'stingy', 'voluntary' => 'compulsory',
            'maximum' => 'minimum', 'guilty' => 'innocent', 'humble' => 'proud',
        ]],
        ['English', 10, 12, 'Which word or phrase is closest in meaning to "%s"?', 'a word and its meaning', null, [
            'ephemeral' => 'short-lived', 'benevolent' => 'kind', 'ubiquitous' => 'found everywhere', 'meticulous' => 'very careful about detail',
            'laconic' => 'using few words', 'arduous' => 'very difficult', 'lucid' => 'clear', 'garrulous' => 'talkative',
            'tenacious' => 'persistent', 'ominous' => 'threatening', 'frugal' => 'thrifty', 'mitigate' => 'make less severe',
        ]],
        ['English', 10, 12, 'Which word means the opposite of "%s"?', 'a word and its opposite', null, [
            'verbose' => 'concise', 'benign' => 'malignant', 'zenith' => 'nadir', 'lenient' => 'strict', 'novice' => 'expert',
            'extravagant' => 'economical', 'conceal' => 'reveal', 'hostile' => 'friendly', 'deteriorate' => 'improve',
            'rigid' => 'flexible', 'affluent' => 'poor',
        ]],
        ['English', 7, 12, 'What does the idiom "%s" mean?', 'an idiom and its meaning', null, [
            'a piece of cake' => 'something very easy', 'once in a blue moon' => 'very rarely', 'spill the beans' => 'reveal a secret',
            'burn the midnight oil' => 'work late into the night', 'under the weather' => 'feeling ill',
            'cost an arm and a leg' => 'be very expensive', 'a blessing in disguise' => 'something good that seemed bad at first',
            'turn a blind eye' => 'deliberately ignore something', 'call it a day' => 'stop working', 'beat around the bush' => 'avoid the main point',
        ]],
        ['English', 7, 12, 'Choose the right words for the blank: %s', 'a sentence and the words that fill it', null, [
            'Each of the students ___ a book.' => ['has', 'have', 'having', 'are'], 'If I ___ you, I would apologise.' => ['were', 'am', 'will be', 'be'],
            'The news ___ good today.' => ['is', 'are', 'were', 'have'], 'By next June she ___ her degree.' => ['will have completed', 'has completed', 'had completed', 'completed'],
            'No sooner had he left ___ it rained.' => ['than', 'then', 'that', 'while'], 'Hardly had we started ___ it rained.' => ['when', 'then', 'that', 'since'],
            'He is senior ___ me.' => ['to', 'than', 'from', 'of'], 'She has been working here ___ 2019.' => ['since', 'for', 'by', 'at'],
        ]],
        ['English', 8, 12, 'Which one word means "%s"?', 'a meaning and its one-word substitute', null, [
            'a person who studies stars and planets' => 'Astronomer', 'a person who cannot read or write' => 'Illiterate',
            'the story of a person\'s life written by that person' => 'Autobiography', 'a place where bees are kept' => 'Apiary',
            'a place where birds are kept' => 'Aviary', 'fear of closed spaces' => 'Claustrophobia', 'a person who loves books' => 'Bibliophile',
            'a person who knows many languages' => 'Polyglot', 'a doctor who treats children' => 'Paediatrician',
        ]],
        ['English', 9, 12, 'Which figure of speech is used in "%s"?', 'an example and its figure of speech', null, [
            'The wind whispered through the trees' => ['Personification', 'Simile', 'Hyperbole', 'Oxymoron'],
            'He is as brave as a lion' => ['Simile', 'Metaphor', 'Personification', 'Oxymoron'],
            'Life is a journey' => ['Metaphor', 'Simile', 'Alliteration', 'Hyperbole'],
            'I have told you a million times' => ['Hyperbole', 'Simile', 'Personification', 'Oxymoron'],
            'Peter Piper picked a peck of pickled peppers' => ['Alliteration', 'Simile', 'Hyperbole', 'Metaphor'],
            'There was a deafening silence' => ['Oxymoron', 'Simile', 'Alliteration', 'Personification'],
        ]],

        // ---- General knowledge ------------------------------------------
        ['General knowledge', 4, 9, 'What is the capital of the Indian state of %s?', 'a state and its capital', 'Which Indian state has %s as its capital?', [
            'Maharashtra' => 'Mumbai', 'Gujarat' => 'Gandhinagar', 'Rajasthan' => 'Jaipur', 'Uttar Pradesh' => 'Lucknow', 'Bihar' => 'Patna',
            'West Bengal' => 'Kolkata', 'Karnataka' => 'Bengaluru', 'Tamil Nadu' => 'Chennai', 'Kerala' => 'Thiruvananthapuram',
            'Odisha' => 'Bhubaneswar', 'Madhya Pradesh' => 'Bhopal', 'Assam' => 'Dispur', 'Goa' => 'Panaji', 'Telangana' => 'Hyderabad',
            'Jharkhand' => 'Ranchi', 'Chhattisgarh' => 'Raipur', 'Sikkim' => 'Gangtok', 'Meghalaya' => 'Shillong', 'Nagaland' => 'Kohima',
        ]],
        ['General knowledge', 5, 12, 'What is the capital of %s?', 'a country and its capital', 'Which country has %s as its capital?', [
            'Japan' => 'Tokyo', 'France' => 'Paris', 'Australia' => 'Canberra', 'Canada' => 'Ottawa', 'Nepal' => 'Kathmandu',
            'China' => 'Beijing', 'Russia' => 'Moscow', 'Egypt' => 'Cairo', 'Brazil' => 'Brasília', 'Germany' => 'Berlin',
            'Italy' => 'Rome', 'Kenya' => 'Nairobi', 'Thailand' => 'Bangkok', 'Bangladesh' => 'Dhaka', 'Turkey' => 'Ankara',
        ]],
        ['General knowledge', 4, 6, 'What is the national %s of India?', 'a national symbol of India and its name', null, [
            'animal' => 'Tiger', 'bird' => 'Peacock', 'flower' => 'Lotus', 'tree' => 'Banyan', 'fruit' => 'Mango',
            'song' => 'Vande Mataram', 'anthem' => 'Jana Gana Mana',
        ]],
        ['General knowledge', 4, 9, 'In which city is the %s?', 'a monument and its city', null, [
            'Taj Mahal' => 'Agra', 'Gateway of India' => 'Mumbai', 'Charminar' => 'Hyderabad', 'Hawa Mahal' => 'Jaipur',
            'Qutub Minar' => 'Delhi', 'Golden Temple' => 'Amritsar', 'Victoria Memorial' => 'Kolkata', 'Bara Imambara' => 'Lucknow', 'Shaniwar Wada' => 'Pune',
        ]],
        ['General knowledge', 4, 10, 'On which date is %s observed?', 'a day and its date', null, [
            'India\'s Independence Day' => '15 August', 'India\'s Republic Day' => '26 January', 'Gandhi Jayanti' => '2 October',
            'Children\'s Day in India' => '14 November', 'Teachers\' Day in India' => '5 September', 'World Environment Day' => '5 June',
            'National Science Day in India' => '28 February', 'World Health Day' => '7 April', 'the International Day of Yoga' => '21 June', 'Human Rights Day' => '10 December',
        ]],
        ['General knowledge', 6, 12, 'What is the currency of %s?', 'a country and its currency', 'Which country uses the ~%s?', [
            'Japan' => 'Yen', 'the United Kingdom' => 'Pound sterling', 'China' => 'Yuan', 'Russia' => 'Rouble', 'Bangladesh' => 'Taka',
            'Thailand' => 'Baht', 'South Africa' => 'Rand', 'South Korea' => 'Won', 'Malaysia' => 'Ringgit',
        ]],
        ['General knowledge', 6, 12, 'With which state is the dance %s traditionally linked?', 'a dance and its state', null, [
            'Bharatanatyam' => 'Tamil Nadu', 'Kathakali' => 'Kerala', 'Bihu' => 'Assam', 'Garba' => 'Gujarat', 'Bhangra' => 'Punjab',
            'Lavani' => 'Maharashtra', 'Kuchipudi' => 'Andhra Pradesh', 'Ghoomar' => 'Rajasthan',
        ]],
        ['General knowledge', 6, 12, 'Who was the first %s?', 'a first and the person', null, [
            'President of India' => 'Rajendra Prasad', 'Prime Minister of India' => 'Jawaharlal Nehru', 'woman Prime Minister of India' => 'Indira Gandhi',
            'woman President of India' => 'Pratibha Patil', 'Indian to travel to space' => 'Rakesh Sharma', 'Indian to win a Nobel Prize' => 'Rabindranath Tagore',
            'Law Minister of independent India' => 'B. R. Ambedkar', 'Home Minister of independent India' => 'Vallabhbhai Patel',
            'Indian to win an individual Olympic gold medal' => 'Abhinav Bindra',
        ]],
        ['General knowledge', 8, 12, 'Who wrote "%s"?', 'a book and its author', null, [
            'The Discovery of India' => 'Jawaharlal Nehru', 'Gitanjali' => 'Rabindranath Tagore', 'Wings of Fire' => 'A. P. J. Abdul Kalam (with Arun Tiwari)',
            'Godan' => 'Munshi Premchand', 'Abhijnanashakuntalam' => 'Kalidasa', 'Ramcharitmanas' => 'Tulsidas', 'Romeo and Juliet' => 'William Shakespeare',
            'Animal Farm' => 'George Orwell', 'The Guide' => 'R. K. Narayan', 'Anandamath' => 'Bankim Chandra Chattopadhyay',
        ]],
        ['General knowledge', 8, 12, 'In which year did this happen: %s?', 'an event and its year', 'Which event took place in %s?', [
            'the First Battle of Panipat' => '1526', 'the Battle of Plassey' => '1757', 'the start of the French Revolution' => '1789',
            'the founding of the Indian National Congress' => '1885', 'the start of the First World War' => '1914',
            'the Jallianwala Bagh massacre' => '1919', 'the Dandi March' => '1930', 'the start of the Second World War' => '1939',
            'the launch of the Quit India Movement' => '1942', 'India\'s independence' => '1947', 'the Constitution of India coming into force' => '1950',
        ]],
        ['General knowledge', 9, 12, 'Which Article of the Constitution of India deals with %s?', 'a subject and its Article', 'What does %s of the Constitution of India deal with?', [
            'equality before the law' => 'Article 14', 'the abolition of untouchability' => 'Article 17', 'freedom of speech and expression' => 'Article 19',
            'protection of life and personal liberty' => 'Article 21', 'the right to education' => 'Article 21A',
            'the right to constitutional remedies' => 'Article 32', 'a uniform civil code' => 'Article 44', 'fundamental duties' => 'Article 51A',
            'amending the Constitution' => 'Article 368',
        ]],
    ],

    'groups' => [
        ['Science', 4, 7, 'mammals', 'a mammal', ['Whale', 'Bat', 'Dolphin', 'Elephant', 'Monkey', 'Tiger'], ['Crocodile', 'Frog', 'Shark', 'Penguin', 'Eagle']],
        ['Science', 4, 6, 'plant-eating animals (herbivores)', 'a plant-eating animal (herbivore)', ['Cow', 'Deer', 'Elephant', 'Rabbit', 'Giraffe', 'Goat'], ['Lion', 'Tiger', 'Eagle', 'Crocodile', 'Wolf']],
        ['Science', 4, 6, 'attracted by a magnet', 'attracted by a magnet', ['Iron nail', 'Steel pin', 'Iron key', 'Nickel bar', 'Cobalt bar'], ['Plastic spoon', 'Wooden ruler', 'Rubber band', 'Glass marble', 'Copper wire']],
        ['Science', 5, 8, 'good conductors of electricity', 'a good conductor of electricity', ['Copper', 'Iron', 'Aluminium', 'Silver', 'Gold'], ['Rubber', 'Dry wood', 'Plastic', 'Glass', 'Dry paper']],
        ['Science', 5, 9, 'renewable sources of energy', 'a renewable source of energy', ['Sunlight', 'Wind', 'Tides', 'Flowing water', 'Biogas'], ['Coal', 'Petroleum', 'Natural gas', 'Diesel']],
        ['Science', 6, 10, 'chemical changes', 'a chemical change', ['Rusting of iron', 'Burning of paper', 'Souring of milk', 'Cooking of food', 'Digestion of food'], ['Melting of ice', 'Breaking of glass', 'Tearing of paper', 'Boiling of water', 'Dissolving sugar in water']],
        ['Science', 7, 10, 'non-metals', 'a non-metal', ['Oxygen', 'Carbon', 'Sulphur', 'Phosphorus', 'Nitrogen'], ['Iron', 'Copper', 'Sodium', 'Gold', 'Zinc']],
        ['Science', 8, 12, 'noble gases', 'a noble gas', ['Helium', 'Neon', 'Argon', 'Krypton', 'Xenon'], ['Nitrogen', 'Oxygen', 'Hydrogen', 'Chlorine', 'Fluorine']],
        ['Science', 9, 12, 'vector quantities', 'a vector quantity', ['Force', 'Velocity', 'Acceleration', 'Momentum', 'Displacement'], ['Mass', 'Speed', 'Distance', 'Energy', 'Temperature']],
        ['Science', 9, 12, 'diseases caused by a virus', 'a disease caused by a virus', ['Influenza', 'Polio', 'Measles', 'AIDS', 'Dengue'], ['Cholera', 'Tuberculosis', 'Typhoid', 'Malaria']],
        ['Science', 10, 12, 's-block elements', 'an s-block element', ['Sodium', 'Potassium', 'Calcium', 'Magnesium', 'Lithium'], ['Chlorine', 'Carbon', 'Iron', 'Oxygen', 'Copper']],

        ['English', 4, 6, 'spelt correctly', 'spelt correctly', ['friend', 'beautiful', 'because', 'library', 'Wednesday', 'answer', 'tomorrow'], ['freind', 'beautifull', 'becuase', 'libary', 'Wensday', 'anser', 'tommorow']],
        ['English', 7, 12, 'spelt correctly', 'spelt correctly', ['necessary', 'receive', 'separate', 'definitely', 'accommodate', 'embarrass', 'occurrence'], ['neccessary', 'recieve', 'seperate', 'definately', 'acommodate', 'embarass', 'occurence']],
        ['English', 4, 7, 'verbs', 'a verb', ['eat', 'write', 'sing', 'carry', 'teach'], ['happy', 'slowly', 'tall', 'honesty', 'beautiful']],
        ['English', 4, 9, 'adjectives', 'an adjective', ['tall', 'honest', 'beautiful', 'narrow', 'heavy'], ['quickly', 'bravery', 'honesty', 'sing', 'happily']],
        ['English', 7, 12, 'abstract nouns', 'an abstract noun', ['honesty', 'freedom', 'courage', 'wisdom', 'childhood'], ['table', 'river', 'teacher', 'pencil', 'mountain']],
        ['English', 8, 12, 'adverbs', 'an adverb', ['quickly', 'happily', 'often', 'carefully', 'seldom'], ['friendly', 'lonely', 'brave', 'narrow', 'honesty']],

        ['General knowledge', 4, 7, 'oceans', 'an ocean', ['Pacific', 'Atlantic', 'Indian', 'Arctic'], ['Mediterranean', 'Caspian', 'Arabian', 'Baltic']],
        ['General knowledge', 4, 7, 'continents', 'a continent', ['Asia', 'Africa', 'Europe', 'Antarctica'], ['India', 'Russia', 'Greenland', 'Japan']],
        ['General knowledge', 5, 12, 'union territories of India', 'a union territory of India', ['Ladakh', 'Puducherry', 'Lakshadweep', 'Chandigarh', 'Delhi'], ['Goa', 'Sikkim', 'Tripura', 'Manipur', 'Kerala']],
        ['General knowledge', 6, 12, 'Indian states with a sea coast', 'an Indian state with a sea coast', ['Gujarat', 'Odisha', 'Kerala', 'Goa', 'Andhra Pradesh'], ['Bihar', 'Rajasthan', 'Punjab', 'Madhya Pradesh', 'Telangana']],
        ['General knowledge', 8, 12, 'mainly kharif crops in India', 'mainly a kharif crop in India', ['Rice', 'Cotton', 'Soybean', 'Bajra'], ['Wheat', 'Mustard', 'Gram', 'Barley']],
        ['General knowledge', 8, 12, 'rivers that flow into the Arabian Sea', 'a river that flows into the Arabian Sea', ['Narmada', 'Tapi', 'Sabarmati', 'Mahi'], ['Godavari', 'Krishna', 'Kaveri', 'Mahanadi']],
        ['General knowledge', 9, 12, 'permanent members of the UN Security Council', 'a permanent member of the UN Security Council', ['China', 'France', 'Russia', 'United Kingdom', 'United States'], ['India', 'Germany', 'Japan', 'Brazil', 'Italy']],
    ],
];
