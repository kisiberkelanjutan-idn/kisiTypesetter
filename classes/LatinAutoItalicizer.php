<?php
/**
 * @file plugins/generic/kisiTypesetter/classes/LatinAutoItalicizer.php
 *
 * Automated scholarly Latin, taxonomic, mineralogical, & foreign-term italicization
 * engine for Kisi Berkelanjutan (EYD V Bahasa Indonesia, AMA Manual of Style 11th ed.,
 * ICMJE, ICNP/ICBN/ICZN, and NLM JATS 1.2):
 *
 *  1. Italicizes scientific names across all domains (animals/fauna, plants/flora/herbs,
 *     fungi/algae, bacteria/parasites/disease vectors, mineralogical & pharmacopoeial
 *     Latin terms, and Latin anatomical/biomedical phrases), including abbreviated
 *     second-mention binomials (e.g., S. aureus, E. coli, A. cordifolia, C. striata)
 *     and morphologically validated unlisted binomials.
 *  2. Keeps taxonomic rank connectors strictly ROMAN (sp., spp., var., subsp.,
 *     ssp., serovar, biovar, f.) and keeps universal Latin abbreviations ROMAN
 *     (e.g., i.e., vs., etc., via). Italicizes "et al." in Indonesian prose (EYD V)
 *     while keeping "et al." ROMAN in English text.
 *  3. Recognizes unassimilated English words and multi-word English phrases inside
 *     Indonesian body sections (Pendahuluan, Metode, Hasil, Pembahasan, Kesimpulan,
 *     Badan Artikel, captions, & footnotes) and automatically italicizes them
 *     while merging contiguous multi-word English phrases into single `<i>...</i>` tags.
 *  4. Preserves author/editor manual `<i>...</i>` spans, author surnames, proper names,
 *     statistical test eponyms, acronyms, URLs/DOIs, and absorbed KBBI Indonesian words.
 */

namespace APP\plugins\generic\kisiTypesetter\classes;

require_once __DIR__ . '/LanguageAuditor.php';

class LatinAutoItalicizer
{
    /**
     * Curated scientific genera across Microbiology, Parasitology, Vectors,
     * Medicinal Plants/Flora, Marine Algae, and Animals/Fauna.
     */
    private const SCIENTIFIC_GENERA = [
        // Clinical Bacteria
        'Staphylococcus', 'Streptococcus', 'Enterococcus', 'Lactococcus', 'Peptostreptococcus',
        'Escherichia', 'Salmonella', 'Shigella', 'Klebsiella', 'Enterobacter', 'Citrobacter',
        'Serratia', 'Proteus', 'Morganella', 'Providencia', 'Yersinia', 'Cronobacter',
        'Pseudomonas', 'Acinetobacter', 'Stenotrophomonas', 'Burkholderia', 'Moraxella',
        'Vibrio', 'Aeromonas', 'Plesiomonas', 'Campylobacter', 'Helicobacter',
        'Mycobacterium', 'Corynebacterium', 'Listeria', 'Bacillus', 'Clostridium', 'Clostridioides',
        'Cutibacterium', 'Propionibacterium', 'Actinomyces', 'Nocardia', 'Streptomyces',
        'Neisseria', 'Haemophilus', 'Bordetella', 'Brucella', 'Francisella', 'Pasteurella', 'Legionella',
        'Treponema', 'Borrelia', 'Leptospira', 'Chlamydia', 'Chlamydophila', 'Mycoplasma', 'Ureaplasma',
        'Rickettsia', 'Orientia', 'Ehrlichia', 'Coxiella', 'Bartonella', 'Gardnerella',
        'Bacteroides', 'Prevotella', 'Porphyromonas', 'Fusobacterium', 'Veillonella',
        'Lactobacillus', 'Lacticaseibacillus', 'Lactiplantibacillus', 'Limosilactobacillus', 'Bifidobacterium',
        // Fungi / Medical Mycology & Macrofungi
        'Candida', 'Aspergillus', 'Cryptococcus', 'Trichophyton', 'Microsporum', 'Epidermophyton',
        'Malassezia', 'Pneumocystis', 'Histoplasma', 'Blastomyces', 'Coccidioides', 'Paracoccidioides',
        'Sporothrix', 'Talaromyces', 'Penicillium', 'Fusarium', 'Rhizopus', 'Mucor', 'Saccharomyces',
        'Ganoderma', 'Pleurotus', 'Lentinula', 'Auricularia', 'Cordyceps', 'Trametes', 'Agaricus',
        // Parasites (Protozoa, Helminths, Ectoparasites) & Disease Vectors
        'Plasmodium', 'Toxoplasma', 'Entamoeba', 'Giardia', 'Trichomonas', 'Cryptosporidium',
        'Cyclospora', 'Cystoisospora', 'Balantidium', 'Leishmania', 'Trypanosoma', 'Babesia', 'Naegleria', 'Acanthamoeba',
        'Ascaris', 'Trichuris', 'Ancylostoma', 'Necator', 'Strongyloides', 'Enterobius', 'Toxocara', 'Trichinella',
        'Wuchereria', 'Brugia', 'Loa', 'Onchocerca', 'Taenia', 'Hymenolepis', 'Diphyllobothrium', 'Echinococcus',
        'Schistosoma', 'Fasciola', 'Fasciolopsis', 'Paragonimus', 'Clonorchis', 'Opisthorchis',
        'Sarcoptes', 'Pediculus', 'Pthirus', 'Demodex', 'Cimex',
        'Aedes', 'Anopheles', 'Culex', 'Mansonia', 'Armigeres', 'Toxorhynchites',
        'Musca', 'Chrysomya', 'Lucilia', 'Periplaneta', 'Blattella', 'Xenopsylla',
        // Medicinal Plants, Phytotherapy, Food Crops & Marine Algae (Indonesia & Global)
        'Anredera', 'Moringa', 'Sauropus', 'Curcuma', 'Zingiber', 'Kaempferia', 'Alpinia', 'Boesenbergia', 'Etlingera',
        'Andrographis', 'Centella', 'Piper', 'Psidium', 'Carica', 'Morinda', 'Garcinia', 'Syzygium', 'Cinnamomum',
        'Allium', 'Aloe', 'Nigella', 'Phaleria', 'Orthosiphon', 'Phyllanthus', 'Annona', 'Averrhoa', 'Hibiscus',
        'Clitoria', 'Ocimum', 'Cymbopogon', 'Pandanus', 'Cocos', 'Musa', 'Zea', 'Oryza', 'Triticum', 'Avena',
        'Glycine', 'Vigna', 'Phaseolus', 'Arachis', 'Ipomoea', 'Manihot', 'Solanum', 'Capsicum', 'Lycopersicon',
        'Citrus', 'Mangifera', 'Nephelium', 'Durio', 'Artocarpus', 'Persea', 'Citrullus', 'Cucumis', 'Cucurbita', 'Momordica',
        'Phoenix', 'Olea', 'Camellia', 'Coffea', 'Theobroma', 'Punica', 'Vitis', 'Fragaria', 'Malus',
        'Eurycoma', 'Tinospora', 'Azadirachta', 'Catharanthus', 'Gynura', 'Strobilanthes', 'Sonchus', 'Pluchea',
        'Graptophyllum', 'Coleus', 'Plectranthus', 'Acorus', 'Caesalpinia', 'Senna', 'Cassia', 'Mimosa', 'Imperata',
        'Tamarindus', 'Sesbania', 'Trigonella', 'Foeniculum', 'Coriandrum', 'Apium', 'Daucus', 'Beta', 'Spinacia',
        'Amaranthus', 'Brassica', 'Raphanus', 'Nasturtium', 'Lactuca', 'Cosmos', 'Tagetes', 'Echinacea',
        'Panax', 'Ginkgo', 'Lavandula', 'Rosmarinus', 'Salvia', 'Mentha', 'Thymus', 'Eucalyptus', 'Melaleuca', 'Ricinus', 'Jatropha',
        'Uncaria', 'Mitragyna', 'Myristica', 'Santalum', 'Aquilaria', 'Aleurites', 'Leucaena', 'Parkia', 'Archidendron',
        'Saccharum', 'Rafflesia', 'Amorphophallus', 'Nepenthes', 'Stevia', 'Silybum', 'Valeriana', 'Hypericum',
        'Eucheuma', 'Kappaphycus', 'Gracilaria', 'Sargassum', 'Spirulina', 'Arthrospira', 'Chlorella', 'Ulva', 'Porphyra',
        'Enhalus', 'Thalassia', 'Cymodocea', 'Rhizophora', 'Avicennia', 'Sonneratia', 'Bruguiera',
        // Animals / Fauna (Model Organisms, Aquatic/Marine Health Sources, Livestock & Wildlife)
        'Homo', 'Rattus', 'Mus', 'Oryctolagus', 'Cavia', 'Mesocricetus', 'Macaca', 'Danio', 'Drosophila', 'Artemia',
        'Canis', 'Felis', 'Sus', 'Equus', 'Bos', 'Bubalus', 'Capra', 'Ovis', 'Gallus', 'Coturnix', 'Anas',
        'Channa', 'Clarias', 'Oreochromis', 'Pangasius', 'Cyprinus', 'Chanos', 'Anguilla', 'Monopterus',
        'Katsuwonus', 'Thunnus', 'Sardinella', 'Decapterus', 'Rastrelliger', 'Epinephelus', 'Lates', 'Osphronemus',
        'Barbonymus', 'Trichogaster', 'Betta', 'Poecilia', 'Gambusia',
        'Stichopus', 'Holothuria', 'Lumbricus', 'Pheretima', 'Hirudo',
        'Penaeus', 'Litopenaeus', 'Macrobrachium', 'Portunus', 'Scylla', 'Perna', 'Anadara', 'Crassostrea', 'Pinctada',
        'Sepia', 'Loligo', 'Octopus', 'Hippocampus',
        'Apis', 'Trigona', 'Tetragonula', 'Heterotrigona', 'Bombyx', 'Hermetia', 'Tenebrio', 'Acheta',
        'Panthera', 'Pongo', 'Elephas', 'Rhinoceros', 'Varanus', 'Chelonia', 'Eretmochelys', 'Dugong',
        'Tarsius', 'Babyrousa', 'Casuarius', 'Leucopsar', 'Paradisaea',
    ];

    /**
     * Common species epithets for abbreviated second-mention binomials (e.g. E. coli, S. aureus, C. striata).
     */
    private const KNOWN_SPECIES_EPITHETS = [
        // Microorganisms
        'coli', 'aureus', 'epidermidis', 'saprophyticus', 'haemolyticus', 'lugdunensis',
        'pyogenes', 'agalactiae', 'pneumoniae', 'mutans', 'mitis', 'sanguinis', 'viridans', 'thermophilus',
        'faecalis', 'faecium', 'typhi', 'paratyphi', 'enteritidis', 'typhimurium', 'choleraesuis',
        'dysenteriae', 'flexneri', 'boydii', 'sonnei', 'cholerae', 'parahaemolyticus', 'vulnificus',
        'tuberculosis', 'leprae', 'bovis', 'avium', 'abscessus', 'smegmatis',
        'aeruginosa', 'fluorescens', 'putida', 'baumannii', 'maltophilia', 'cepacia', 'pseudomallei',
        'oxytoca', 'aerogenes', 'cloacae', 'marcescens', 'mirabilis', 'vulgaris', 'morganii',
        'pestis', 'enterocolitica', 'pseudotuberculosis', 'pylori', 'jejuni', 'fetus',
        'difficile', 'tetani', 'botulinum', 'perfringens', 'septicum', 'anthracis', 'cereus', 'subtilis',
        'monocytogenes', 'diphtheriae', 'gonorrhoeae', 'meningitidis', 'influenzae', 'ducreyi',
        'pertussis', 'parapertussis', 'melitensis', 'abortus', 'suis', 'tularensis', 'pneumophila',
        'pallidum', 'pertenue', 'burgdorferi', 'interrogans', 'trachomatis', 'psittaci',
        'vaginalis', 'fragilis', 'melaninogenica', 'intermedia', 'gingivalis', 'nucleatum',
        'acnes', 'acidophilus', 'rhamnosus', 'casei', 'plantarum', 'reuteri', 'bulgaricus', 'longum', 'bifidum',
        // Fungi & Algae
        'albicans', 'glabrata', 'tropicalis', 'parapsilosis', 'krusei', 'auris', 'dubliniensis',
        'fumigatus', 'flavus', 'niger', 'terreus', 'neoformans', 'gattii', 'rubrum', 'mentagrophytes', 'furfur', 'jirovecii',
        'lucidum', 'ostreatus', 'edodes', 'auricula-judae', 'sinensis', 'versicolor', 'cottonii', 'alvarezii', 'verrucosa', 'polycystum', 'platensis',
        // Parasites & Vectors
        'falciparum', 'vivax', 'malariae', 'ovale', 'knowlesi', 'gondii', 'histolytica', 'dispar',
        'lamblia', 'duodenalis', 'intestinalis', 'hominis', 'parvum', 'donovani', 'infantum', 'tropica', 'major',
        'brucei', 'cruzi', 'lumbricoides', 'trichiura', 'duodenale', 'americanus', 'stercoralis', 'vermicularis',
        'bancrofti', 'malayi', 'timori', 'solium', 'saginata', 'haematobium', 'mansoni', 'japonicum', 'hepatica',
        'scabiei', 'capitis', 'humanus', 'pubis',
        'aegypti', 'albopictus', 'scutellaris', 'sundaicus', 'subpictus', 'maculatus', 'aconitus', 'barbirostris', 'quinquefasciatus',
        // Medicinal Plants & Food Crops
        'cordifolia', 'oleifera', 'androgynus', 'longa', 'xanthorrhiza', 'zedoaria', 'arvensis', 'crispus',
        'officinale', 'officinalis', 'galanga', 'pandurata', 'rotunda', 'paniculata', 'asiatica', 'pudica', 'cylindrica',
        'betle', 'crocatum', 'nigrum', 'retrofractum', 'guajava', 'papaya', 'citrifolia', 'mangostana',
        'polyanthum', 'aromaticum', 'cumini', 'aqueum', 'zeylanicum', 'burmannii', 'verum',
        'sativum', 'sativa', 'cepa', 'fistulosum', 'vera', 'barbadensis', 'macrocarpa', 'aristatus', 'stamineus',
        'niruri', 'urinaria', 'emblica', 'muricata', 'squamosa', 'reticulata', 'bilimbi', 'carambola',
        'sabdariffa', 'rosa-sinensis', 'tiliaceus', 'ternatea', 'basilicum', 'tenuiflorum', 'sanctum',
        'citratus', 'nardus', 'amaryllifolius', 'nucifera', 'paradisiaca', 'acuminata', 'balbisiana',
        'mays', 'max', 'radiata', 'unguiculata', 'batatas', 'aquatica', 'esculenta', 'tuberosum',
        'melongena', 'lycopersicum', 'annuum', 'frutescens', 'torvum', 'aurantifolia', 'limon', 'maxima', 'hystrix',
        'indica', 'lappaceum', 'zibethinus', 'heterophyllus', 'altilis', 'lanatus', 'melo', 'charantia',
        'dactylifera', 'europaea', 'arabica', 'canephora', 'cacao', 'granatum', 'vinifera',
        'longifolia', 'crispa', 'procumbens', 'pictum', 'blumei', 'sappan', 'alata', 'fistula', 'angustifolia',
        'tamarindi', 'grandiflora', 'foenum-graecum', 'vulgare', 'graveolens', 'carota', 'oleracea', 'rapa',
        'rebaudiana', 'biloba', 'ginseng', 'purpurea', 'cajuputi', 'globulus', 'leucocephala', 'speciosa', 'fragrans',
        // Fauna / Animals
        'domestica', 'domesticus', 'americana', 'germanica', 'norvegicus', 'musculus', 'sapiens', 'cuniculus', 'porcellus',
        'auratus', 'fascicularis', 'nemestrina', 'taurus', 'bubalis', 'hircus', 'aries', 'scrofa', 'lupus', 'catus', 'caballus',
        'gallus', 'platyrhynchos', 'striata', 'gariepinus', 'batrachus', 'niloticus', 'mossambicus', 'hypophthalmus',
        'carpio', 'chanos', 'bicolor', 'marmorata', 'albus', 'pelamis', 'albacares', 'obesus', 'lemuru', 'russelli', 'kanagurta',
        'fuscoguttatus', 'calcarifer', 'goramy', 'gonionotus', 'pectoralis', 'splendens', 'reticulata', 'rerio', 'salina',
        'hermanii', 'scabra', 'atra', 'rubellus', 'medicinalis', 'monodon', 'vannamei', 'rosenbergii', 'pelagicus', 'serrata',
        'viridis', 'granosa', 'gigas', 'kuda', 'mellifera', 'cerana', 'dorsata', 'laeviceps', 'itama', 'mori', 'illucens', 'molitor',
        'tigris', 'pygmaeus', 'maximus', 'sondaicus', 'komodoensis', 'mydas', 'imbricata', 'dugon', 'casuarius',
    ];

    /**
     * Multi-word Latin phrases, anatomical/obstetric/pathological Latin terms,
     * and mineralogical / pharmacopoeial Latin compounds.
     */
    private const LATIN_PHRASES = [
        // Biomedical & Scholarly Latin Phrases (AMA / EYD V)
        'in vitro', 'in vivo', 'in situ', 'ex vivo', 'in utero', 'in silico',
        'in toto', 'in ovo', 'in planta', 'de novo', 'de facto', 'de jure',
        'ad libitum', 'ab initio', 'per os', 'per se', 'per vaginam', 'per anum',
        'per rectum', 'per primam', 'per secundam', 'a priori', 'a posteriori',
        'post hoc', 'post mortem', 'ante mortem', 'rigor mortis', 'livor mortis',
        'algor mortis', 'sine qua non', 'ceteris paribus', 'mutatis mutandis',
        'sensu lato', 'sensu stricto', 'inter alia', 'prima facie', 'modus operandi',
        'status quo', 'vice versa', 'ad hoc', 'per capita', 'bona fide',
        'sui generis', 'ex officio', 'ipso facto', 'in absentia', 'cum laude',
        'magna cum laude', 'summa cum laude', 'et cetera', 'nota bene', 'locus standi',
        // Latin Anatomical / Clinical / Obstetric Terms
        'lochia rubra', 'lochia serosa', 'lochia alba', 'vernix caseosa',
        'striae gravidarum', 'linea nigra', 'linea alba', 'hyperemesis gravidarum',
        'placenta previa', 'corpus luteum', 'foramen ovale', 'ductus arteriosus',
        'vena cava', 'aorta abdominalis', 'stratum corneum', 'nucleus pulposus',
        'os sacrum', 'os pubis', 'os femoris', 'labia majora', 'labia minora',
        // Latin Mineralogical & Pharmacopoeial Compounds
        'natrii chloridum', 'natrium chloridum', 'natrii bicarbonas',
        'kalii chloridum', 'kalium chloridum', 'kalii iodidum', 'kalium iodidum',
        'calcarea carbonica', 'calcarea fluorica', 'calcarea phosphorica',
        'calcii carbonas', 'calcii lactas', 'calcii gluconas', 'calcii hydroxidum',
        'calcii chloridum', 'calcii oxalas', 'ferri sulfas', 'ferrum metallicum',
        'ferrosus sulfas', 'magnesii sulfas', 'magnesii oxidum', 'magnesii carbonas',
        'magnesium sulfuricum', 'zinci oxidum', 'zinci sulfas', 'zincum oxydatum',
        'argenti nitras', 'cupri sulfas', 'cuprum metallicum',
        'aluminii hydroxidum', 'aluminii sulfas', 'barii sulfas', 'bismuthi subnitras',
        'lithii carbonas', 'plumbi acetas', 'hydrargyri chloridum', 'sodii chloridum',
        'silicea terra', 'terra alba', 'bolus alba', 'talcum venetum', 'kaolinum ponderosum',
        'acidum hydrochloricum', 'acidum sulfuricum', 'acidum nitricum',
        'acidum boricum', 'acidum salicylicum', 'acidum ascorbicum', 'acidum citricum',
        'aqua destillata', 'aqua demineralisata', 'aqua purificata',
        'oleum ricini', 'oleum olivae', 'oleum cocos', 'oleum cajuputi', 'oleum menthae piperitae',
        'vaselinum album', 'vaselinum flavum', 'cera alba', 'cera flava',
        'adeps lanae', 'mel depuratum', 'gummi arabicum',
        'amylum oryzae', 'amylum manihot', 'amylum solani',
        // Unassimilated Mineral & Chemical Nomenclature (EN/Latin crystal & inorganic pairs)
        'calcium oxalate', 'calcium carbonate', 'calcium phosphate',
        'calcium pyrophosphate', 'calcium hydroxide', 'calcium chloride',
        'magnesium sulfate', 'ferrous sulfate', 'zinc oxide', 'silver nitrate',
        'copper sulfate', 'sodium chloride', 'potassium chloride', 'potassium iodide',
    ];

    /**
     * Standalone Latin & unassimilated mineral / element / crystal terms italicized in Indonesian scientific prose.
     */
    private const MINERAL_LATIN_SINGLES = [
        'ferrum', 'cuprum', 'zincum', 'hydrargyrum', 'stannum', 'stibium',
        'aurum', 'argentum', 'plumbum', 'silicea', 'kaolinum', 'talcum', 'bentonitum',
        'hydroxyapatite', 'halite', 'calcite', 'aragonite', 'dolomite', 'fluorite',
        'apatite', 'gypsum', 'quartz', 'hematite', 'magnetite', 'pyrite', 'malachite',
        'galena', 'sphalerite', 'cinnabar', 'feldspar', 'vermiculite', 'perovskite',
        'ilmenite', 'montmorillonite', 'chrysotile', 'crocidolite', 'weddellite',
        'whewellite', 'struvite', 'brushite', 'rhodochrosite', 'chalcopyrite', 'azurite',
    ];

    /**
     * Multi-word English clinical, methodological, & statistical phrases commonly embedded
     * inside Indonesian scientific full-text paragraphs (italicized per EYD V).
     */
    private const ENGLISH_SCIENTIFIC_PHRASES = [
        'early initiation of breastfeeding',
        'one-group pretest-posttest',
        'independent sample t-test',
        'randomized controlled trial',
        'food frequency questionnaire',
        'theory of planned behavior',
        'health belief model',
        'kangaroo mother care',
        'very low birth weight',
        'stratified random sampling',
        'systematic random sampling',
        'simple random sampling',
        'skin-to-skin contact',
        'cross-sectional study',
        'prospective cohort',
        'retrospective cohort',
        'exclusive breastfeeding',
        'complementary feeding',
        'mother-infant bonding',
        'bonding attachment',
        'postpartum depression',
        'postpartum hemorrhage',
        'postpartum blues',
        'coping mechanism',
        'quality of life',
        'nutritional status',
        'low birth weight',
        'gestational age',
        'body mass index',
        'confidence interval',
        'standard deviation',
        'interquartile range',
        'purposive sampling',
        'accidental sampling',
        'consecutive sampling',
        'convenience sampling',
        'snowball sampling',
        'cluster sampling',
        'quota sampling',
        'total sampling',
        'informed consent',
        'intervention group',
        'treatment group',
        'control group',
        'case-control study',
        'case-control',
        'cross-sectional',
        'cross sectional',
        'cohort study',
        'controlled trial',
        'quasi-experimental',
        'quasi-experiment',
        'pre-experimental',
        'true experimental',
        'observational analytic',
        'descriptive analytic',
        'pretest-posttest',
        'paired t-test',
        'independent t-test',
        'logistic regression',
        'linear regression',
        'multiple regression',
        'normality test',
        'homogeneity test',
        'goodness of fit',
        'odds ratio',
        'risk ratio',
        'relative risk',
        'hazard ratio',
        'effect size',
        'power analysis',
        'recall bias',
        'selection bias',
        'confounding factor',
        'cut-off point',
        'gold standard',
        'evidence-based practice',
        'evidence-based medicine',
        'evidence-based',
        'early detection',
        'burnout syndrome',
        'antenatal care',
        'intranatal care',
        'postnatal care',
        'perinatal care',
        'health education',
        'health promotion',
        'mental health',
        'public health',
        'primary health care',
        'golden hour',
        'baby blues',
        'rooming-in',
        'skin-to-skin',
        'self-efficacy',
        'self-care',
        'self-management',
        'self-esteem',
        'follow-up',
        'drop-out',
        'cut-off',
        'pre-test',
        'post-test',
        'exact test',
        '24-hour food recall',
    ];

    /**
     * Unassimilated English medical/research single words to italicize in Indonesian prose
     * (including terms also whitelisted in hunspell-id/medical_terms.txt).
     */
    private const FORCED_ENGLISH_IN_ID_WORDS = [
        'stunting', 'wasting', 'underweight', 'overweight', 'burnout', 'telemonitoring',
        'prelacteal', 'colostrum', 'postpartum', 'breastfeeding', 'skin-to-skin',
        'cross-sectional', 'follow-up', 'drop-out', 'cut-off', 'self-efficacy', 'self-care',
        'pretest', 'posttest', 'pre-test', 'post-test', 'purposive', 'accidental',
        'informed', 'consent', 'software', 'hardware', 'website', 'online', 'offline',
        'checklist', 'feedback', 'screening', 'outcome', 'outcomes', 'baseline',
        'endline', 'questionnaire', 'empowerment', 'journaling', 'mindfulness',
    ];

    /**
     * English noun heads that should merge into a preceding confirmed English modifier
     * (e.g., "random sampling", "nutritional status", "control group") without italicizing
     * those words when used alone as normal Indonesian nouns ("total responden", "kadar mineral").
     */
    private const MERGEABLE_TRAILING_EN_HEADS = [
        'sampling', 'status', 'data', 'score', 'test', 'study', 'care', 'bias',
        'group', 'level', 'rate', 'risk', 'index', 'point', 'design', 'model',
        'tool', 'scale', 'form', 'system', 'support', 'therapy', 'training',
    ];

    /**
     * Connectors that stay inside a contiguous English multi-word phrase when sandwiched
     * between two confirmed English tokens (e.g., "early initiation of breastfeeding").
     */
    private const EN_PHRASE_CONNECTORS = [
        'of', 'in', 'on', 'at', 'to', 'by', 'or', 'as', 'and', 'the', 'for', 'with', 'from', 'a', 'an',
    ];

    /**
     * Words that must NEVER be italicized as English/Latin words inside Indonesian prose:
     * Indonesian particles/affix morphemes, abbreviations, statistical eponyms, brands,
     * places, and already-absorbed KBBI medical terms.
     */
    private const NON_FOREIGN_SKIP_WORDS = [
        // Statistical / clinical / academic eponyms & tests
        'mann', 'whitney', 'mann-whitney', 'kruskal', 'wallis', 'kruskal-wallis',
        'kolmogorov', 'smirnov', 'kolmogorov-smirnov', 'shapiro', 'wilk', 'shapiro-wilk',
        'wilcoxon', 'pearson', 'spearman', 'fisher', 'yates', 'mcnemar', 'kaplan', 'meier',
        'cronbach', 'likert', 'apgar', 'barthel', 'glasgow', 'hamilton', 'katz',
        // Software, tools, platforms, & bibliographic systems
        'spss', 'excel', 'word', 'windows', 'android', 'google', 'whatsapp', 'zoom',
        'microsoft', 'stata', 'graphpad', 'prism', 'mendeley', 'zotero', 'ojs', 'pkp',
        'amelica', 'jats', 'vancouver', 'scopus', 'pubmed', 'sinta', 'doaj', 'garuda',
        // Units, stats labels, & universal abbreviations
        'p-value', 'mg', 'dl', 'ml', 'kg', 'cm', 'mm', 'ug', 'mcg', 'mmhg', 'iu', 'mmol',
        'et', 'al', 'eg', 'ie', 'vs', 'etc', 'via',
        // Prefixes & hyphenated Indonesian components
        'sub', 'non', 'pasca', 'pra', 'antar', 'multi', 'semi', 'ultra', 'super',
        'ekstra', 'extra', 'mikro', 'micro', 'makro', 'macro', 'nano', 'meta', 'para',
        'peri', 'post', 'pre', 'anti', 'auto', 'neo',
        // Absorbed KBBI / Indonesian academic & health words
        'mineral', 'data', 'total', 'normal', 'oral', 'positif', 'negatif', 'minimal',
        'maksimal', 'valid', 'analisis', 'klinis', 'status', 'median', 'bias', 'email',
        'monitoring', 'antenatal', 'postnatal', 'neonatal', 'perinatal', 'intranatal',
        'observasional', 'intervensi', 'univariat', 'bivariat', 'multivariat', 'kuesioner',
        'level', 'video', 'audio', 'foto', 'internet', 'grup', 'kontrol', 'tes', 'skor',
        'uji', 'tabel', 'gambar', 'stres', 'anemia', 'edukasi', 'komunitas', 'puskesmas',
        'posyandu', 'rsud', 'kemenkes', 'dinkes', 'depkes', 'riskesdas', 'bblr', 'asi', 'imd',
    ];

    /**
     * Common Indonesian & English function/content words that must NEVER be absorbed as a lowercase species epithet
     * when a genus name is used standalone (e.g., "Infeksi Candida pada ibu" -> "<i>Candida</i> pada ibu").
     */
    private const NON_EPITHET_STOPWORDS = [
        // Indonesian
        'adalah', 'ialah', 'merupakan', 'yaitu', 'yakni', 'pada', 'dalam', 'dari', 'untuk', 'dengan', 'tanpa',
        'yang', 'dan', 'atau', 'serta', 'tetapi', 'namun', 'karena', 'sebab', 'oleh', 'sebagai', 'terhadap',
        'antara', 'melalui', 'setelah', 'sebelum', 'selama', 'hingga', 'sampai', 'dapat', 'bisa', 'akan',
        'telah', 'sudah', 'belum', 'masih', 'tidak', 'bukan', 'sangat', 'lebih', 'paling', 'kurang', 'cukup',
        'banyak', 'sedikit', 'semua', 'seluruh', 'setiap', 'beberapa', 'berbagai', 'jenis', 'spesies', 'bakteri',
        'jamur', 'parasit', 'nyamuk', 'vektor', 'larva', 'jentik', 'ekstrak', 'rebusan', 'daun', 'buah', 'biji',
        'akar', 'batang', 'rimpang', 'minyak', 'tepung', 'serbuk', 'infeksi', 'kolonisasi', 'pertumbuhan',
        'aktivitas', 'efektivitas', 'uji', 'isolat', 'strain', 'galur', 'positif', 'negatif', 'resisten', 'sensitif',
        'menyebabkan', 'menunjukkan', 'memiliki', 'mengandung', 'menghambat', 'menurunkan', 'meningkatkan',
        'ditemukan', 'diisolasi', 'diketahui', 'digunakan', 'diberikan', 'dibandingkan', 'termasuk', 'seperti',
        // English
        'and', 'or', 'but', 'nor', 'for', 'yet', 'with', 'without', 'from', 'into', 'onto', 'upon', 'within',
        'among', 'between', 'through', 'during', 'before', 'after', 'under', 'over', 'above', 'below', 'against',
        'is', 'are', 'was', 'were', 'has', 'have', 'had', 'can', 'could', 'may', 'might', 'will', 'would', 'should',
        'that', 'which', 'who', 'whom', 'whose', 'this', 'these', 'those', 'such', 'other', 'another', 'both',
        'each', 'every', 'all', 'some', 'many', 'most', 'more', 'less', 'fewer', 'only', 'also', 'even', 'still',
        'not', 'than', 'as', 'at', 'by', 'in', 'of', 'on', 'to', 'up', 'via', 'per',
        'species', 'genus', 'strain', 'strains', 'isolates', 'isolate', 'bacteria', 'fungus', 'fungi', 'parasite',
        'mosquito', 'larvae', 'vector', 'extract', 'leaf', 'leaves', 'seed', 'seeds', 'fruit', 'root', 'oil',
        'infection', 'infections', 'colonization', 'growth', 'activity', 'assay', 'test', 'positive', 'negative',
        'caused', 'causes', 'showed', 'shows', 'inhibited', 'inhibits', 'isolated', 'detected', 'found', 'used',
        // Taxonomic connectors (always roman!)
        'sp', 'spp', 'var', 'subsp', 'ssp', 'serovar', 'biovar', 'pv', 'cv', 'f',
    ];

    /**
     * Capitalized non-genus words that might precede "sp."/"spp." or a lowercase word and must be ignored.
     */
    private const NON_GENUS_WORDS = [
        'Tabel', 'Table', 'Gambar', 'Figure', 'Fig', 'Bab', 'Chapter', 'Vol', 'Volume', 'No', 'Nomor',
        'Hal', 'Page', 'Data', 'Hasil', 'Metode', 'Kelompok', 'Kategori', 'Jenis', 'Spesies',
        'Desa', 'Kecamatan', 'Kabupaten', 'Kota', 'Provinsi', 'Puskesmas', 'Posyandu', 'Rumah', 'Klinik',
        'Universitas', 'Poltekkes', 'Institut', 'Sekolah', 'Fakultas', 'Prodi', 'Bagian', 'Sub',
        'Pendahuluan', 'Pembahasan', 'Kesimpulan', 'Saran', 'Abstrak', 'Abstract', 'Keterangan', 'Catatan',
        'Sumber', 'Penelitian', 'Analisis', 'Efektivitas', 'Pengaruh', 'Hubungan', 'Faktor', 'Tingkat',
        'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /**
     * Format all relevant text fields across an entire article payload.
     */
    public static function formatArticle(array $articleData, int &$changesCount = 0): array
    {
        $changesCount = 0;
        $extraEpithets = self::collectDocumentEpithets($articleData);
        $ignoreSet = self::buildArticleProperNounIgnoreSet($articleData);

        $apply = static function (string $val, string $lang, string $contextMode) use (&$changesCount, $extraEpithets, $ignoreSet): string {
            if (trim($val) === '') {
                return $val;
            }
            $effectiveLang = $lang;
            if ($effectiveLang === 'id' && $contextMode !== 'metadata') {
                $plainVal = self::stripInlineTags($val);
                if (LanguageAuditor::detectLanguage($plainVal) === 'en') {
                    $effectiveLang = 'en';
                }
            }
            $formatted = self::formatText($val, $effectiveLang, $extraEpithets, $ignoreSet, $contextMode);
            if ($formatted !== $val) {
                $changesCount++;
            }
            return $formatted;
        };

        // Titles, keywords, SDGs, & Abstracts: apply scientific Latin & taxonomic nomenclature
        // (preserving existing formatting semantics for title_id & abstract_id metadata while still catching
        // animal, plant, bacterial, fungal, mineral, and Latin phrase italics).
        foreach (['title_id', 'keywords_id', 'sdgs_id'] as $idField) {
            if (isset($articleData[$idField]) && is_string($articleData[$idField])) {
                $articleData[$idField] = $apply($articleData[$idField], 'id', 'metadata');
            }
        }
        foreach (['title_en', 'keywords_en', 'sdgs_en'] as $enField) {
            if (isset($articleData[$enField]) && is_string($articleData[$enField])) {
                $articleData[$enField] = $apply($articleData[$enField], 'en', 'metadata');
            }
        }

        if (!empty($articleData['abstract_id']) && is_array($articleData['abstract_id'])) {
            foreach (['pendahuluan_metode', 'hasil', 'kesimpulan_saran', 'raw'] as $k) {
                if (isset($articleData['abstract_id'][$k]) && is_string($articleData['abstract_id'][$k])) {
                    $articleData['abstract_id'][$k] = $apply($articleData['abstract_id'][$k], 'id', 'metadata');
                }
            }
        }

        if (!empty($articleData['abstract_en']) && is_array($articleData['abstract_en'])) {
            foreach (['intro_methods', 'results', 'conclusions_recommendations', 'raw'] as $k) {
                if (isset($articleData['abstract_en'][$k]) && is_string($articleData['abstract_en'][$k])) {
                    $articleData['abstract_en'][$k] = $apply($articleData['abstract_en'][$k], 'en', 'metadata');
                }
            }
        }

        // Detect dominant body language for prose rules:
        // Indonesian body sections auto-italicize BOTH Latin names/phrases AND English words/phrases.
        $bodySample = '';
        foreach ((array) ($articleData['sections'] ?? []) as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $blk) {
                if (is_array($blk) && !empty($blk['text'])) {
                    $bodySample .= ' ' . self::stripInlineTags((string) $blk['text']);
                    if (strlen($bodySample) > 1200) {
                        break 2;
                    }
                }
            }
        }
        $bodyLang = trim($bodySample) !== '' ? LanguageAuditor::detectLanguage($bodySample) : 'id';

        if (!empty($articleData['sections']) && is_array($articleData['sections'])) {
            foreach ($articleData['sections'] as $secKey => $blocks) {
                if (!is_array($blocks)) {
                    continue;
                }
                foreach ($blocks as $bIdx => $blk) {
                    if (is_string($blk)) {
                        $articleData['sections'][$secKey][$bIdx] = $apply($blk, $bodyLang, 'body_prose');
                        continue;
                    }
                    if (!is_array($blk)) {
                        continue;
                    }
                    foreach (['text', 'caption', 'footnote'] as $bk) {
                        if (isset($blk[$bk]) && is_string($blk[$bk]) && $blk[$bk] !== '') {
                            $articleData['sections'][$secKey][$bIdx][$bk] = $apply($blk[$bk], $bodyLang, 'body_prose');
                        }
                    }
                    if (($blk['type'] ?? '') === 'table' && !empty($blk['rows']) && is_array($blk['rows'])) {
                        foreach ($blk['rows'] as $rIdx => $row) {
                            if (!is_array($row)) {
                                continue;
                            }
                            foreach ($row as $cIdx => $cell) {
                                if (is_array($cell) && isset($cell['text']) && is_string($cell['text']) && $cell['text'] !== '') {
                                    $articleData['sections'][$secKey][$bIdx]['rows'][$rIdx][$cIdx]['text'] = $apply($cell['text'], $bodyLang, 'table_cell');
                                }
                            }
                        }
                    }
                }
            }
        }

        return $articleData;
    }

    /**
     * Format a single text string with `<i>...</i>` tags according to scholarly biomedical standards.
     *
     * @param string $text Input text (may already contain `<i>...</i>` or `<em>...</em>`)
     * @param string $lang 'id' (EYD V: italicize Latin, "et al.", & English words in body) or 'en' (AMA: taxonomy & Latin phrases only)
     * @param array<int, string> $extraSpeciesEpithets Additional lowercase species epithets seen in the document
     * @param array<string, bool> $ignoreSet Lowercase author/reference proper nouns to leave un-italicized
     * @param string $contextMode 'body_prose' | 'metadata' | 'table_cell'
     */
    private static function safePregReplace(string $pattern, string $replacement, string $subject): string
    {
        $res = @preg_replace($pattern, $replacement, $subject);
        return is_string($res) ? $res : $subject;
    }

    private static function safePregReplaceCallback(string $pattern, callable $callback, string $subject): string
    {
        $res = @preg_replace_callback($pattern, $callback, $subject);
        return is_string($res) ? $res : $subject;
    }

    public static function formatText(
        string $text,
        string $lang = 'id',
        array $extraSpeciesEpithets = [],
        array $ignoreSet = [],
        string $contextMode = 'body_prose'
    ): string {
        $text = LanguageAuditor::sanitizeXmlUtf8Text($text);
        if (trim($text) === '') {
            return $text;
        }

        $out = self::normalizeInlineItalicTags($text);

        // 1. Fix over-italicized taxonomic rank connectors inside existing <i>...</i> tags:
        //    e.g., "<i>Salmonella sp.</i>" -> "<i>Salmonella</i> sp."
        $out = self::safePregReplace(
            '#<i>\s*([A-Z][a-z]{2,}(?:\s+[a-z][a-z\-]{2,})?)\s+(spp?\.|var\.|subsp\.|ssp\.|serovar|biovar)\s+([a-z][a-z\-]{2,})\s*</i>#u',
            '<i>$1</i> $2 <i>$3</i>',
            $out
        );
        $out = self::safePregReplace(
            '#<i>\s*([A-Z][a-z]{2,})\s+(spp?\.)\s*</i>#u',
            '<i>$1</i> $2',
            $out
        );

        // 2. Unwrap universally roman abbreviations if accidentally italicized (e.g., i.e., vs., etc.)
        $out = self::safePregReplace(
            '#<i>\s*(e\.g\.|i\.e\.|vs\.?|etc\.|via)\s*</i>#iu',
            '$1',
            $out
        );
        if ($lang === 'en') {
            $out = self::safePregReplace('#<i>\s*(et\s+al\.?)\s*</i>#iu', '$1', $out);
        }

        // 3. Apply automatic italicization ONLY on segments outside existing <i>...</i> (and <sup>/<sub>) tags
        //    so author/editor custom italics, bold <b>...</b>, superscript, and subscript spans are preserved intact!
        $segments = self::splitInlineStyleSegments($out);
        $rebuilt = '';
        foreach ($segments as $seg) {
            $inner = ($seg['italic'] || !empty($seg['sup']) || !empty($seg['sub']))
                ? $seg['text']
                : self::italicizePlainSegment($seg['text'], $lang, $extraSpeciesEpithets, $ignoreSet, $contextMode);
            if (!empty($seg['sub'])) {
                $inner = '<sub>' . $inner . '</sub>';
            } elseif (!empty($seg['sup'])) {
                $inner = '<sup>' . $inner . '</sup>';
            }
            if ($seg['italic']) {
                $inner = '<i>' . $inner . '</i>';
            }
            if ($seg['bold']) {
                $inner = '<b>' . $inner . '</b>';
            }
            $rebuilt .= $inner;
        }

        return self::normalizeInlineItalicTags($rebuilt);
    }

    /**
     * Normalize inline typography tags (`<em>` -> `<i>`, `<strong>` -> `<b>`, `<sup>`, `<sub>`),
     * preserve nested bold/italic/sup/sub cleanly, and drop empty/unbalanced tags.
     */
    public static function normalizeInlineItalicTags(string $text): string
    {
        $text = LanguageAuditor::sanitizeXmlUtf8Text($text);
        if (
            $text === ''
            || (stripos($text, '<i') === false && stripos($text, '<em') === false
                && stripos($text, '<b') === false && stripos($text, '<strong') === false
                && stripos($text, '<sup') === false && stripos($text, '<sub') === false)
        ) {
            return $text;
        }

        $s = self::safePregReplace('#<\s*(/?)\s*em\s*>#iu', '<$1i>', $text);
        $s = self::safePregReplace('#<\s*(/?)\s*strong\s*>#iu', '<$1b>', $s);
        $s = self::safePregReplace('#<\s*(/?)\s*(i|b|sup|sub)\s*>#iu', '<$1$2>', $s);

        $segments = self::splitInlineStyleSegments($s);
        $clean = '';
        foreach ($segments as $seg) {
            $t = $seg['text'];
            if ($t === '') {
                continue;
            }
            $hasSup = !empty($seg['sup']);
            $hasSub = !empty($seg['sub']);
            if (!$seg['bold'] && !$seg['italic'] && !$hasSup && !$hasSub) {
                $clean .= $t;
                continue;
            }
            if (trim($t) === '') {
                $clean .= $t;
                continue;
            }
            if (preg_match('/^(\s*)(.*?)(\s*)$/us', $t, $m)) {
                $core = $m[2];
                if ($hasSub) {
                    $core = '<sub>' . $core . '</sub>';
                } elseif ($hasSup) {
                    $core = '<sup>' . $core . '</sup>';
                }
                if ($seg['italic']) {
                    $core = '<i>' . $core . '</i>';
                }
                if ($seg['bold']) {
                    $core = '<b>' . $core . '</b>';
                }
                $clean .= $m[1] . $core . $m[3];
            } else {
                $core = $hasSub ? ('<sub>' . $t . '</sub>') : ($hasSup ? ('<sup>' . $t . '</sup>') : $t);
                if ($seg['italic']) {
                    $core = '<i>' . $core . '</i>';
                }
                if ($seg['bold']) {
                    $core = '<b>' . $core . '</b>';
                }
                $clean .= $core;
            }
        }

        $clean = self::safePregReplace('#</i>(\s*)<i>#u', '$1', $clean);
        $clean = self::safePregReplace('#</b>(\s*)<b>#u', '$1', $clean);
        $clean = self::safePregReplace('#</sup><sup>#u', '', $clean);
        $clean = self::safePregReplace('#</sub><sub>#u', '', $clean);
        return $clean;
    }

    /**
     * Strip `<i>`, `<em>`, `<b>`, `<strong>`, `<sup>`, and `<sub>` tags while keeping all inner text intact.
     */
    public static function stripInlineTags(string $text): string
    {
        if (
            $text === ''
            || (stripos($text, '<i') === false && stripos($text, '<em') === false
                && stripos($text, '<b') === false && stripos($text, '<strong') === false
                && stripos($text, '<sup') === false && stripos($text, '<sub') === false)
        ) {
            return $text;
        }
        return self::safePregReplace('#<\s*/?\s*(?:i|em|b|strong|sup|sub)\s*>#iu', '', $text);
    }

    /**
     * Split a string containing inline `<i>`/`<em>`, `<b>`/`<strong>`, `<sup>`, and `<sub>` tags into ordered runs.
     * Merges adjacent runs with identical formatting flags cleanly.
     *
     * @return array<int, array{text: string, bold: bool, italic: bool, sup: bool, sub: bool}>
     */
    public static function splitInlineStyleSegments(string $text): array
    {
        if ($text === '') {
            return [];
        }
        if (
            stripos($text, '<i') === false
            && stripos($text, '<em') === false
            && stripos($text, '<b') === false
            && stripos($text, '<strong') === false
            && stripos($text, '<sup') === false
            && stripos($text, '<sub') === false
        ) {
            return [['text' => $text, 'bold' => false, 'italic' => false, 'sup' => false, 'sub' => false]];
        }

        $tokens = preg_split('#(<\s*/?\s*(?:i|em|b|strong|sup|sub)\s*>)#iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens)) {
            return [['text' => self::stripInlineTags($text), 'bold' => false, 'italic' => false, 'sup' => false, 'sub' => false]];
        }

        $boldDepth = 0;
        $italicDepth = 0;
        $vertStack = [];
        $out = [];
        foreach ($tokens as $tok) {
            if (preg_match('#^<\s*(/?)\s*(i|em|b|strong|sup|sub)\s*>$#iu', $tok, $tm)) {
                $isClose = $tm[1] === '/';
                $tag = strtolower($tm[2]);
                if ($tag === 'b' || $tag === 'strong') {
                    $boldDepth = $isClose ? max(0, $boldDepth - 1) : ($boldDepth + 1);
                } elseif ($tag === 'i' || $tag === 'em') {
                    $italicDepth = $isClose ? max(0, $italicDepth - 1) : ($italicDepth + 1);
                } elseif ($tag === 'sup' || $tag === 'sub') {
                    if ($isClose) {
                        for ($vi = count($vertStack) - 1; $vi >= 0; $vi--) {
                            if ($vertStack[$vi] === $tag) {
                                array_splice($vertStack, $vi, 1);
                                break;
                            }
                        }
                    } else {
                        $vertStack[] = $tag;
                    }
                }
                continue;
            }
            if ($tok === '') {
                continue;
            }
            $isB = $boldDepth > 0;
            $isI = $italicDepth > 0;
            $activeVert = !empty($vertStack) ? $vertStack[count($vertStack) - 1] : '';
            $isSup = ($activeVert === 'sup');
            $isSub = ($activeVert === 'sub');
            $cnt = count($out);
            if (
                $cnt > 0
                && $out[$cnt - 1]['bold'] === $isB
                && $out[$cnt - 1]['italic'] === $isI
                && $out[$cnt - 1]['sup'] === $isSup
                && $out[$cnt - 1]['sub'] === $isSub
            ) {
                $out[$cnt - 1]['text'] .= $tok;
            } else {
                $out[] = ['text' => $tok, 'bold' => $isB, 'italic' => $isI, 'sup' => $isSup, 'sub' => $isSub];
            }
        }

        return $out;
    }

    /**
     * Split a string containing `<i>...</i>` (or `<em>...</em>`) into ordered runs (preserves backwards compatibility).
     *
     * @return array<int, array{text: string, italic: bool}>
     */
    public static function splitInlineItalicSegments(string $text): array
    {
        $styleSegs = self::splitInlineStyleSegments($text);
        $out = [];
        foreach ($styleSegs as $seg) {
            $cnt = count($out);
            if ($cnt > 0 && $out[$cnt - 1]['italic'] === $seg['italic']) {
                $out[$cnt - 1]['text'] .= $seg['text'];
            } else {
                $out[] = ['text' => $seg['text'], 'italic' => $seg['italic']];
            }
        }
        return $out;
    }

    /**
     * Scan article text once to learn any species epithets paired with known genera in this manuscript,
     * enabling accurate second-mention abbreviation matching (e.g. "Anredera cordifolia" -> "A. cordifolia").
     */
    public static function collectDocumentEpithets(array $articleData): array
    {
        $blobs = [
            (string) ($articleData['title_id'] ?? ''),
            (string) ($articleData['title_en'] ?? ''),
            (string) ($articleData['abstract_id']['pendahuluan_metode'] ?? ''),
            (string) ($articleData['abstract_id']['hasil'] ?? ''),
            (string) ($articleData['abstract_id']['kesimpulan_saran'] ?? ''),
            (string) ($articleData['abstract_en']['intro_methods'] ?? ''),
            (string) ($articleData['abstract_en']['results'] ?? ''),
            (string) ($articleData['abstract_en']['conclusions_recommendations'] ?? ''),
        ];
        foreach ((array) ($articleData['sections'] ?? []) as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach ($blocks as $blk) {
                if (is_array($blk)) {
                    $blobs[] = (string) ($blk['text'] ?? '');
                    $blobs[] = (string) ($blk['caption'] ?? '');
                }
            }
        }

        $corpus = self::stripInlineTags(implode(' ', $blobs));
        if (trim($corpus) === '') {
            return [];
        }

        $generaRx = self::getGeneraAlternationRegex();
        $stopLookup = self::getStopwordLookup();
        $found = [];

        if (preg_match_all('/\b(' . $generaRx . ')\s+([a-z][a-z\-]{2,})\b/u', $corpus, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $ep = strtolower($m[2]);
                if (!isset($stopLookup[$ep])) {
                    $found[$ep] = true;
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Collect proper names (authors, editors, journal/publisher names, cited author surnames, capitalized places)
     * without accidentally sweeping generic English nouns from affiliations (e.g., "Department of Public Health").
     */
    public static function buildArticleProperNounIgnoreSet(array $articleData): array
    {
        $set = [];
        $addNamesFromString = static function (string $str) use (&$set): void {
            if ($str === '') {
                return;
            }
            if (preg_match_all('/[A-Za-zÀ-ÿ\'\-]{2,}/u', $str, $m)) {
                foreach ($m[0] as $w) {
                    $set[mb_strtolower($w, 'UTF-8')] = true;
                }
            }
        };

        foreach ((array) ($articleData['authors'] ?? []) as $au) {
            $addNamesFromString((string) ($au['name'] ?? ''));
            $aff = (string) ($au['affiliation'] ?? '');
            if (preg_match_all('/\b([A-Z][A-Za-zÀ-ÿ\'\-]{2,})\b/u', $aff, $am)) {
                foreach ($am[1] as $capTok) {
                    $lower = mb_strtolower($capTok, 'UTF-8');
                    if (!in_array($lower, [
                        'health', 'public', 'science', 'sciences', 'medical', 'medicine',
                        'nursing', 'midwifery', 'nutrition', 'pharmacy', 'study', 'program',
                        'department', 'faculty', 'university', 'institute', 'college', 'school',
                        'hospital', 'center', 'centre', 'community', 'ministry', 'research',
                    ], true)) {
                        $set[$lower] = true;
                    }
                }
            }
        }
        $addNamesFromString((string) ($articleData['corresponding_name'] ?? ''));
        $addNamesFromString((string) ($articleData['review_editor'] ?? ''));

        foreach ((array) ($articleData['referensi'] ?? []) as $ref) {
            if (preg_match_all('/\b([A-Z][A-Za-zÀ-ÿ\'\-]{2,})\b/u', (string) $ref, $rm)) {
                foreach ($rm[1] as $cw) {
                    $lower = mb_strtolower($cw, 'UTF-8');
                    if (!LanguageAuditor::isStrictEnglishDictionaryWord($lower)) {
                        $set[$lower] = true;
                    }
                }
            }
        }

        return $set;
    }

    /**
     * Italicize taxonomic names (animals, plants, microbes), minerals, Latin phrases,
     * EYD V "et al.", and English words/phrases inside Indonesian body sections cleanly
     * using placeholder locks to guarantee zero nested or broken tags.
     */
    private static function italicizePlainSegment(
        string $segment,
        string $lang,
        array $extraEpithets = [],
        array $ignoreSet = [],
        string $contextMode = 'body_prose'
    ): string {
        if (trim($segment) === '') {
            return $segment;
        }

        $placeholders = [];
        $lockSpan = static function (string $replacement) use (&$placeholders): string {
            $key = "\x02LAI" . count($placeholders) . "\x03";
            $placeholders[$key] = $replacement;
            return $key;
        };

        // 0. Lock URLs, DOIs, emails, and existing placeholder markers
        $work = self::safePregReplaceCallback(
            '#(?:https?://\S+|\b10\.\d{4,9}/\S+|\b\S+@\S+\.\S+)#u',
            static fn (array $m): string => $lockSpan($m[0]),
            $segment
        );

        $generaRx = self::getGeneraAlternationRegex();
        $stopLookup = self::getStopwordLookup();
        $nonGenusLookup = self::getNonGenusLookup();
        $mineralSingleLookup = self::getMineralSingleLookup();

        // 1. Curated Scientific Genera (Animals/Fauna, Plants/Flora, Fungi, Bacteria, Parasites, Vectors)
        $work = self::safePregReplaceCallback(
            '/\b(' . $generaRx . ')(?:\s+(spp?\.))?(?:\s+([a-z][a-z\-]{2,})(?:\s+(var\.|subsp\.|ssp\.|f\.)\s+([a-z][a-z\-]{2,}))?)?\b/u',
            static function (array $m) use ($stopLookup, $lockSpan): string {
                $genus = $m[1];
                $spConnector = $m[2] ?? '';
                $epithet = $m[3] ?? '';
                $infraRank = $m[4] ?? '';
                $infraEpithet = $m[5] ?? '';

                if ($spConnector !== '') {
                    $tail = ($epithet !== '') ? (' ' . $epithet) : '';
                    return $lockSpan('<i>' . $genus . '</i>') . ' ' . $spConnector . $tail;
                }

                if ($epithet !== '') {
                    $epLower = strtolower($epithet);
                    if (isset($stopLookup[$epLower])) {
                        return $lockSpan('<i>' . $genus . '</i>') . ' ' . $epithet
                            . ($infraRank !== '' ? (' ' . $infraRank . ' ' . $infraEpithet) : '');
                    }
                    if ($infraRank !== '' && $infraEpithet !== '' && !isset($stopLookup[strtolower($infraEpithet)])) {
                        return $lockSpan('<i>' . $genus . ' ' . $epithet . '</i>') . ' ' . $infraRank . ' ' . $lockSpan('<i>' . $infraEpithet . '</i>');
                    }
                    return $lockSpan('<i>' . $genus . ' ' . $epithet . '</i>')
                        . ($infraRank !== '' ? (' ' . $infraRank . ' ' . $infraEpithet) : '');
                }

                return $lockSpan('<i>' . $genus . '</i>');
            },
            $work
        );

        // 2. Any Capitalized Genus explicitly followed by "sp." or "spp."
        $work = self::safePregReplaceCallback(
            '/\b([A-Z][a-z]{3,})\s+(spp?\.)(?!\w)/u',
            static function (array $m) use ($nonGenusLookup, $lockSpan): string {
                if (isset($nonGenusLookup[strtolower($m[1])])) {
                    return $m[0];
                }
                return $lockSpan('<i>' . $m[1] . '</i>') . ' ' . $m[2];
            },
            $work
        );

        // 3. Morphological Detector for Unlisted Animal / Plant / Microbe Binomials ("Genus species")
        $work = self::safePregReplaceCallback(
            '/\b([A-Z][a-z]{3,})\s+([a-z][a-z\-]{3,})(?:\s+(var\.|subsp\.|ssp\.|f\.)\s+([a-z][a-z\-]{2,}))?\b/u',
            static function (array $m) use ($nonGenusLookup, $stopLookup, $ignoreSet, $lockSpan): string {
                $genus = $m[1];
                $epithet = $m[2];
                $infraRank = $m[3] ?? '';
                $infraEp = $m[4] ?? '';

                $gLower = strtolower($genus);
                $eLower = strtolower($epithet);

                if (isset($nonGenusLookup[$gLower]) || isset($ignoreSet[$gLower]) || isset($stopLookup[$eLower])) {
                    return $m[0];
                }
                // Genus must not be an ordinary Indonesian or common English word
                if (LanguageAuditor::isStrictIndonesianWord($gLower) || LanguageAuditor::isStrictEnglishDictionaryWord($gLower)) {
                    return $m[0];
                }
                // Epithet must not be a normal Indonesian word and must either be known Latin epithet or carry Latin suffix
                if (LanguageAuditor::isStrictIndonesianWord($eLower) || LanguageAuditor::isStrictEnglishDictionaryWord($eLower)) {
                    return $m[0];
                }
                if (!preg_match('/(?:us|a|um|is|es|ae|i|ii|ensis|iensis|oides|formis|folia|folium|flora|florus|carpa|carpus|phylla|phyllus|sperma|coccus|bacter|myces|ella|ata|atus|atum|osa|osus|osum|ina|inus|inum|ica|icus|icum|aria|cola|phila|philus|vorus|gena|fera|ferus)$/u', $eLower)) {
                    return $m[0];
                }

                if ($infraRank !== '' && $infraEp !== '' && !isset($stopLookup[strtolower($infraEp)])) {
                    return $lockSpan('<i>' . $genus . ' ' . $epithet . '</i>') . ' ' . $infraRank . ' ' . $lockSpan('<i>' . $infraEp . '</i>');
                }
                return $lockSpan('<i>' . $genus . ' ' . $epithet . '</i>')
                    . ($infraRank !== '' ? (' ' . $infraRank . ' ' . $infraEp) : '');
            },
            $work
        );

        // 4. Abbreviated Second-Mention Binomials (e.g., E. coli, S. aureus, A. cordifolia, C. striata)
        $epithetsRx = self::getEpithetsAlternationRegex($extraEpithets);
        $work = self::safePregReplaceCallback(
            '/\b([A-Z])\.\s+(' . $epithetsRx . ')\b/u',
            static fn (array $m): string => $lockSpan('<i>' . $m[1] . '. ' . $m[2] . '</i>'),
            $work
        );

        // 5. Curated Latin Phrases, Anatomical/Obstetric Terms, & Mineralogical/Pharmacopoeial Latin Compounds
        $latinPhrasesRx = self::getLatinPhrasesAlternationRegex();
        $work = self::safePregReplaceCallback(
            '/\b(' . $latinPhrasesRx . ')\b/iu',
            static fn (array $m): string => $lockSpan('<i>' . $m[1] . '</i>'),
            $work
        );

        // 6. Standalone Non-Assimilated Mineral & Chemical Latin/English Nomenclature (e.g., ferrum, cuprum, quartz, hydroxyapatite)
        $mineralSingleRx = self::getMineralSingleAlternationRegex();
        $work = self::safePregReplaceCallback(
            '/\b(' . $mineralSingleRx . ')\b/iu',
            static fn (array $m): string => $lockSpan('<i>' . $m[1] . '</i>'),
            $work
        );

        // 7. Indonesian EYD V "et al." rule
        if ($lang === 'id') {
            $work = self::safePregReplaceCallback(
                '/\b(et\s+al)(\.?)(?!\w)/iu',
                static function (array $m) use ($lockSpan): string {
                    $dot = $m[2] !== '' ? '.' : '';
                    return $lockSpan('<i>' . $m[1] . $dot . '</i>');
                },
                $work
            );
        }

        // 8. English Words & Phrases inside Indonesian Body Sections (Pendahuluan, Metode, Hasil, Pembahasan, Kesimpulan, Badan Artikel)
        if ($lang === 'id' && ($contextMode === 'body_prose' || $contextMode === 'table_cell')) {
            // 8a. Curated multi-word English scientific/clinical/statistical phrases & hyphenated compounds
            $enPhrasesRx = self::getEnglishPhrasesAlternationRegex();
            $work = self::safePregReplaceCallback(
                '/\b(' . $enPhrasesRx . ')\b/iu',
                static fn (array $m): string => $lockSpan('<i>' . $m[1] . '</i>'),
                $work
            );

            // 8b. General SCOWL US English token + contiguous multi-word phrase span detector in body prose
            if ($contextMode === 'body_prose') {
                $work = self::italicizeRemainingEnglishSpans($work, $ignoreSet, $mineralSingleLookup, $lockSpan);
            }
        }

        if (!empty($placeholders)) {
            $work = strtr($work, $placeholders);
        }

        return $work;
    }

    /**
     * Scan plain segments of Indonesian body prose for remaining English words & contiguous English phrases
     * (merging consecutive English words + intervening connectors such as "of", "and", "in" into a single <i>...</i> span).
     */
    private static function italicizeRemainingEnglishSpans(
        string $text,
        array $ignoreSet,
        array $mineralSingleLookup,
        callable $lockSpan
    ): string {
        if (!preg_match_all('/[A-Za-z]+(?:-[A-Za-z]+)*|\x02LAI\d+\x03/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return $text;
        }

        $forcedEnLookup = self::getForcedEnglishLookup();
        $mergeHeadLookup = self::getMergeableHeadLookup();
        $connectorLookup = self::getConnectorLookup();
        $skipLookup = self::getNonForeignSkipLookup();

        $tokenCount = count($matches[0]);
        $flags = []; // 'en' | 'conn' | 'head' | 'other'
        $tokens = [];

        for ($i = 0; $i < $tokenCount; $i++) {
            $tok = $matches[0][$i][0];
            $off = $matches[0][$i][1];
            $tokens[] = ['text' => $tok, 'offset' => $off, 'end' => $off + strlen($tok)];

            if (str_starts_with($tok, "\x02LAI")) {
                $flags[] = 'locked';
                continue;
            }

            $lower = strtolower($tok);

            // Classify special short roles cleanly first
            if (isset($connectorLookup[$lower])) {
                $flags[] = 'conn';
                continue;
            }

            // Never italicize ALL-CAPS acronyms (ASI, WHO, SDGs, SPSS, BMI, BBLR)
            if (strlen($tok) <= 10 && preg_match('/^[A-Z0-9\-]+$/', $tok)) {
                $flags[] = 'other';
                continue;
            }

            if (
                isset($skipLookup[$lower])
                || isset($ignoreSet[$lower])
                || isset($mineralSingleLookup[$lower])
            ) {
                if (isset($mergeHeadLookup[$lower])) {
                    $flags[] = 'head';
                } else {
                    $flags[] = 'other';
                }
                continue;
            }

            // Mid-sentence capitalized single words are treated as proper nouns/brands unless forced
            $firstChar = $tok[0];
            $isCapitalized = ($firstChar >= 'A' && $firstChar <= 'Z');
            if ($isCapitalized && !isset($forcedEnLookup[$lower])) {
                $before = substr($text, 0, $off);
                $trimmedBefore = rtrim($before);
                $atSentenceStart = ($trimmedBefore === '')
                    || (bool) preg_match('/(?:[.!?]|:\s*)$/u', $trimmedBefore)
                    || str_ends_with($trimmedBefore, '(')
                    || str_ends_with($trimmedBefore, '"');
                if (!$atSentenceStart) {
                    $flags[] = 'other';
                    continue;
                }
            }

            // Explicit forced unassimilated English medical terms (e.g., stunting, wasting, breastfeeding)
            if (isset($forcedEnLookup[$lower])) {
                $flags[] = 'en';
                continue;
            }

            if (isset($mergeHeadLookup[$lower])) {
                $flags[] = 'head';
                continue;
            }

            // Standalone token >= 3 chars confirmed English and NOT strict KBBI/Hunspell Indonesian
            if (strlen($lower) >= 3 && !LanguageAuditor::isStrictIndonesianWord($lower)) {
                if (LanguageAuditor::isStrictEnglishDictionaryWord($lower)) {
                    // Reject partial acronym/hyphenated forms whose every alphabetic piece is an Indonesian prefix/abbr
                    $flags[] = 'en';
                    continue;
                }
            }

            $flags[] = 'other';
        }

        // Build contiguous English spans [startIdx..endIdx] (gap must be pure spaces only)
        $spans = [];
        $i = 0;
        while ($i < $tokenCount) {
            if ($flags[$i] !== 'en') {
                $i++;
                continue;
            }

            $startIdx = $i;
            $endIdx = $i;
            $j = $i + 1;
            while ($j < $tokenCount) {
                $gap = substr($text, $tokens[$endIdx]['end'], $tokens[$j]['offset'] - $tokens[$endIdx]['end']);
                if (!preg_match('/^\s+$/u', $gap)) {
                    break;
                }
                if ($flags[$j] === 'en' || $flags[$j] === 'head') {
                    $endIdx = $j;
                    $j++;
                    continue;
                }
                // Bridge 1 connector word only if followed directly by another English word/head separated cleanly by whitespace
                if ($flags[$j] === 'conn' && ($j + 1) < $tokenCount && ($flags[$j + 1] === 'en' || $flags[$j + 1] === 'head')) {
                    $gapAfterConn = substr($text, $tokens[$j]['end'], $tokens[$j + 1]['offset'] - $tokens[$j]['end']);
                    if (preg_match('/^\s+$/u', $gapAfterConn)) {
                        $endIdx = $j + 1;
                        $j += 2;
                        continue;
                    }
                }
                break;
            }

            $spans[] = [
                'start' => $tokens[$startIdx]['offset'],
                'end' => $tokens[$endIdx]['end'],
            ];
            $i = $endIdx + 1;
        }

        if (empty($spans)) {
            return $text;
        }

        $out = '';
        $cursor = 0;
        foreach ($spans as $sp) {
            if ($sp['start'] > $cursor) {
                $out .= substr($text, $cursor, $sp['start'] - $cursor);
            }
            $phrase = substr($text, $sp['start'], $sp['end'] - $sp['start']);
            $out .= $lockSpan('<i>' . $phrase . '</i>');
            $cursor = $sp['end'];
        }
        if ($cursor < strlen($text)) {
            $out .= substr($text, $cursor);
        }

        return $out;
    }

    private static function getGeneraAlternationRegex(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $unique = array_values(array_unique(array_map('ucfirst', self::SCIENTIFIC_GENERA)));
        usort($unique, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $cached = implode('|', array_map(static fn (string $g): string => preg_quote($g, '/'), $unique));
        return $cached;
    }

    private static function getEpithetsAlternationRegex(array $extraEpithets = []): string
    {
        static $baseList = null;
        if ($baseList === null) {
            $baseList = array_values(array_unique(array_map('strtolower', self::KNOWN_SPECIES_EPITHETS)));
        }
        $merged = empty($extraEpithets)
            ? $baseList
            : array_values(array_unique(array_merge($baseList, array_map('strtolower', $extraEpithets))));
        usort($merged, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return implode('|', array_map(static fn (string $e): string => preg_quote($e, '/'), $merged));
    }

    private static function getLatinPhrasesAlternationRegex(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $phrases = array_values(array_unique(self::LATIN_PHRASES));
        usort($phrases, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $escaped = array_map(static fn (string $p): string => str_replace('\ ', '\s+', preg_quote($p, '/')), $phrases);
        $cached = implode('|', $escaped);
        return $cached;
    }

    private static function getMineralSingleAlternationRegex(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $list = array_values(array_unique(self::MINERAL_LATIN_SINGLES));
        usort($list, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $cached = implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $list));
        return $cached;
    }

    private static function getEnglishPhrasesAlternationRegex(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $phrases = array_values(array_unique(self::ENGLISH_SCIENTIFIC_PHRASES));
        usort($phrases, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $escaped = array_map(static fn (string $p): string => str_replace('\ ', '\s+', preg_quote($p, '/')), $phrases);
        $cached = implode('|', $escaped);
        return $cached;
    }

    private static function getStopwordLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::NON_EPITHET_STOPWORDS), true);
        }
        return $lookup;
    }

    private static function getNonGenusLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::NON_GENUS_WORDS), true);
        }
        return $lookup;
    }

    private static function getMineralSingleLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::MINERAL_LATIN_SINGLES), true);
        }
        return $lookup;
    }

    private static function getForcedEnglishLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::FORCED_ENGLISH_IN_ID_WORDS), true);
        }
        return $lookup;
    }

    private static function getMergeableHeadLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::MERGEABLE_TRAILING_EN_HEADS), true);
        }
        return $lookup;
    }

    private static function getConnectorLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::EN_PHRASE_CONNECTORS), true);
        }
        return $lookup;
    }

    private static function getNonForeignSkipLookup(): array
    {
        static $lookup = null;
        if ($lookup === null) {
            $lookup = array_fill_keys(array_map('strtolower', self::NON_FOREIGN_SKIP_WORDS), true);
        }
        return $lookup;
    }
}
