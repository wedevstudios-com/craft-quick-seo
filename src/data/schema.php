<?php

/**
 * The structured data types the plugin makes, as Google documents them. It's data so that it can follow
 * Google's changes without touching code.
 *
 * Checked against https://developers.google.com/search/docs/appearance/structured-data on 2026-12-22.
 *
 * For each type:
 * - `main`: the schema.org type of the page's main item, when it isn't the key;
 * - `page`: the type of the page itself, when it isn't WebPage. Types without properties only change the page;
 * - `objects`: the types of nested objects, by their path;
 * - `fixed`: references every item gets;
 * - `properties`: what can come from the page's fields. `path` is where a value goes, when it isn't the key.
 *   `level` is `required` or `recommended` when Google says so. `auto` is where the value comes from until
 *   someone chooses a field. `with` is a property without which this one means nothing;
 * - `oneOf`: groups of properties of which Google wants at least one, with their level.
 */

$rating = [
    'ratingValue' => ['label' => 'Average rating', 'kind' => 'number', 'path' => 'aggregateRating.ratingValue', 'with' => 'ratingCount'],
    'ratingCount' => ['label' => 'Number of ratings', 'kind' => 'integer', 'path' => 'aggregateRating.ratingCount', 'with' => 'ratingValue'],
];
$availability = ['InStock', 'OutOfStock', 'PreOrder', 'BackOrder', 'SoldOut', 'LimitedAvailability', 'Discontinued', 'InStoreOnly', 'OnlineOnly'];

$article = [
    'label' => 'Article',
    'fixed' => ['publisher' => 'identity', 'mainEntityOfPage' => 'webpage', 'inLanguage' => 'language'],
    'properties' => [
        'headline' => ['label' => 'Headline', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'title'],
        'description' => ['label' => 'Description', 'kind' => 'text', 'auto' => 'description'],
        'image' => ['label' => 'Images', 'kind' => 'images', 'level' => 'recommended', 'auto' => 'image'],
        'datePublished' => ['label' => 'Published', 'kind' => 'date', 'level' => 'recommended', 'auto' => 'postDate'],
        'dateModified' => ['label' => 'Updated', 'kind' => 'date', 'level' => 'recommended', 'auto' => 'dateUpdated'],
        'author' => ['label' => 'Authors', 'kind' => 'people', 'level' => 'recommended', 'auto' => 'author'],
        'articleSection' => ['label' => 'Topic', 'kind' => 'text'],
        'keywords' => ['label' => 'Keywords', 'kind' => 'list'],
    ],
];

return [
    'checked' => '2026-12-22',

    'types' => [
        'Article' => $article,
        'NewsArticle' => ['label' => 'News article'] + $article,
        'BlogPosting' => ['label' => 'Blog post'] + $article,

        'Event' => [
            'label' => 'Event',
            'objects' => ['location' => 'Place', 'offers' => 'Offer'],
            'fixed' => ['url' => 'url'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'startDate' => ['label' => 'Start', 'kind' => 'date', 'level' => 'required'],
                'endDate' => ['label' => 'End', 'kind' => 'date', 'level' => 'recommended'],
                'locationName' => ['label' => 'Venue', 'kind' => 'text', 'path' => 'location.name', 'level' => 'recommended'],
                'locationAddress' => ['label' => 'Address', 'kind' => 'address', 'path' => 'location.address', 'level' => 'required'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'description'],
                'image' => ['label' => 'Images', 'kind' => 'images', 'level' => 'recommended', 'auto' => 'image'],
                'eventStatus' => ['label' => 'Status', 'kind' => 'choice', 'choices' => ['EventScheduled', 'EventPostponed', 'EventRescheduled', 'EventCancelled'], 'url' => true],
                'organizer' => ['label' => 'Organizer', 'kind' => 'organization', 'level' => 'recommended', 'auto' => 'identity'],
                'performer' => ['label' => 'Performers', 'kind' => 'people', 'level' => 'recommended'],
                'price' => ['label' => 'Ticket price', 'kind' => 'number', 'path' => 'offers.price', 'level' => 'recommended'],
                'priceCurrency' => ['label' => 'Currency', 'kind' => 'currency', 'path' => 'offers.priceCurrency', 'auto' => 'price', 'with' => 'price'],
                'offerUrl' => ['label' => 'Ticket page', 'kind' => 'url', 'path' => 'offers.url', 'auto' => 'url', 'with' => 'price'],
                'availability' => ['label' => 'Availability', 'kind' => 'choice', 'choices' => $availability, 'url' => true, 'path' => 'offers.availability', 'with' => 'price'],
                'offerValidFrom' => ['label' => 'On sale from', 'kind' => 'date', 'path' => 'offers.validFrom', 'with' => 'price'],
            ],
        ],

        'Recipe' => [
            'label' => 'Recipe',
            'objects' => ['nutrition' => 'NutritionInformation', 'aggregateRating' => 'AggregateRating'],
            'fixed' => ['mainEntityOfPage' => 'webpage', 'inLanguage' => 'language'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'image' => ['label' => 'Images', 'kind' => 'images', 'level' => 'required', 'auto' => 'image'],
                'recipeIngredient' => ['label' => 'Ingredients', 'kind' => 'list', 'level' => 'recommended'],
                'recipeInstructions' => ['label' => 'Steps', 'kind' => 'steps', 'level' => 'recommended'],
                'prepTime' => ['label' => 'Preparation time', 'kind' => 'duration', 'level' => 'recommended'],
                'cookTime' => ['label' => 'Cooking time', 'kind' => 'duration', 'level' => 'recommended'],
                'totalTime' => ['label' => 'Total time', 'kind' => 'duration', 'level' => 'recommended'],
                'recipeYield' => ['label' => 'Servings', 'kind' => 'text', 'level' => 'recommended'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'description'],
                'author' => ['label' => 'Authors', 'kind' => 'people', 'level' => 'recommended', 'auto' => 'author'],
                'datePublished' => ['label' => 'Published', 'kind' => 'date', 'level' => 'recommended', 'auto' => 'postDate'],
                'recipeCategory' => ['label' => 'Meal', 'kind' => 'text', 'level' => 'recommended'],
                'recipeCuisine' => ['label' => 'Cuisine', 'kind' => 'text', 'level' => 'recommended'],
                'keywords' => ['label' => 'Keywords', 'kind' => 'list', 'level' => 'recommended'],
                'calories' => ['label' => 'Calories per serving', 'kind' => 'calories', 'path' => 'nutrition.calories', 'level' => 'recommended'],
            ] + $rating,
        ],

        'JobPosting' => [
            'label' => 'Job',
            'objects' => ['jobLocation' => 'Place', 'baseSalary' => 'MonetaryAmount', 'baseSalary.value' => 'QuantitativeValue'],
            'fixed' => ['url' => 'url'],
            'properties' => [
                'title' => ['label' => 'Job title', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'description' => ['label' => 'Full description', 'kind' => 'html', 'level' => 'required', 'auto' => 'text'],
                'datePosted' => ['label' => 'Posted', 'kind' => 'date', 'level' => 'required', 'auto' => 'postDate'],
                'validThrough' => ['label' => 'Apply until', 'kind' => 'date', 'level' => 'recommended', 'auto' => 'expiryDate'],
                'hiringOrganization' => ['label' => 'Employer', 'kind' => 'organization', 'level' => 'required', 'auto' => 'identity'],
                'jobLocation' => ['label' => 'Workplace address', 'kind' => 'address', 'path' => 'jobLocation.address'],
                'remote' => ['label' => 'Fully remote', 'kind' => 'flag', 'value' => 'TELECOMMUTE', 'path' => 'jobLocationType'],
                'applicantLocationRequirements' => ['label' => 'Countries remote staff can live in', 'kind' => 'countries'],
                'employmentType' => ['label' => 'Employment type', 'kind' => 'choice', 'level' => 'recommended', 'choices' => ['FULL_TIME', 'PART_TIME', 'CONTRACTOR', 'TEMPORARY', 'INTERN', 'VOLUNTEER', 'PER_DIEM', 'OTHER']],
                'salary' => ['label' => 'Salary', 'kind' => 'number', 'path' => 'baseSalary.value.value', 'level' => 'recommended'],
                'salaryFrom' => ['label' => 'Salary from', 'kind' => 'number', 'path' => 'baseSalary.value.minValue'],
                'salaryTo' => ['label' => 'Salary to', 'kind' => 'number', 'path' => 'baseSalary.value.maxValue'],
                'salaryUnit' => ['label' => 'Salary per', 'kind' => 'choice', 'choices' => ['HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR'], 'path' => 'baseSalary.value.unitText', 'with' => ['salary', 'salaryFrom']],
                'salaryCurrency' => ['label' => 'Salary currency', 'kind' => 'currency', 'path' => 'baseSalary.currency', 'auto' => 'salary', 'with' => ['salary', 'salaryFrom']],
                'directApply' => ['label' => 'Visitors apply on this page', 'kind' => 'boolean', 'level' => 'recommended'],
                'identifier' => ['label' => 'Reference number', 'kind' => 'text', 'level' => 'recommended'],
            ],
            'oneOf' => [['properties' => ['jobLocation', 'remote'], 'level' => 'required']],
        ],

        'VideoObject' => [
            'label' => 'Video',
            'fixed' => ['mainEntityOfPage' => 'webpage', 'inLanguage' => 'language'],
            'properties' => [
                'name' => ['label' => 'Title', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'thumbnailUrl' => ['label' => 'Thumbnail', 'kind' => 'imageUrls', 'level' => 'required', 'auto' => 'image'],
                'uploadDate' => ['label' => 'Published', 'kind' => 'date', 'level' => 'required', 'auto' => 'postDate'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'description'],
                'contentUrl' => ['label' => 'Video file', 'kind' => 'url'],
                'embedUrl' => ['label' => 'Player address', 'kind' => 'url'],
                'duration' => ['label' => 'Length', 'kind' => 'duration', 'level' => 'recommended'],
                'expires' => ['label' => 'Available until', 'kind' => 'date', 'auto' => 'expiryDate'],
            ],
            'oneOf' => [['properties' => ['contentUrl', 'embedUrl'], 'level' => 'recommended']],
        ],

        'ProfilePage' => [
            'label' => 'Profile of a person',
            'page' => 'ProfilePage',
            'main' => 'Person',
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'alternateName' => ['label' => 'Other name', 'kind' => 'text', 'level' => 'recommended'],
                'description' => ['label' => 'About', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'description'],
                'image' => ['label' => 'Photo', 'kind' => 'images', 'level' => 'recommended', 'auto' => 'image'],
                'jobTitle' => ['label' => 'Job title', 'kind' => 'text'],
                'sameAs' => ['label' => 'Profiles elsewhere', 'kind' => 'urls', 'level' => 'recommended'],
            ],
        ],

        'SoftwareApplication' => [
            'label' => 'Software',
            'objects' => ['offers' => 'Offer', 'aggregateRating' => 'AggregateRating'],
            'fixed' => ['url' => 'url'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'auto' => 'description'],
                'image' => ['label' => 'Images', 'kind' => 'images', 'auto' => 'image'],
                'price' => ['label' => 'Price (0 when free)', 'kind' => 'number', 'path' => 'offers.price', 'level' => 'required'],
                'priceCurrency' => ['label' => 'Currency', 'kind' => 'currency', 'path' => 'offers.priceCurrency', 'auto' => 'price', 'with' => 'price'],
                'applicationCategory' => ['label' => 'Category', 'kind' => 'choice', 'level' => 'recommended', 'choices' => [
                    'GameApplication', 'SocialNetworkingApplication', 'TravelApplication', 'ShoppingApplication', 'SportsApplication', 'LifestyleApplication',
                    'BusinessApplication', 'DesignApplication', 'DeveloperApplication', 'DriverApplication', 'EducationalApplication', 'HealthApplication',
                    'FinanceApplication', 'SecurityApplication', 'BrowserApplication', 'CommunicationApplication', 'DesktopEnhancementApplication',
                    'EntertainmentApplication', 'MultimediaApplication', 'HomeApplication', 'UtilitiesApplication', 'ReferenceApplication',
                ]],
                'operatingSystem' => ['label' => 'Operating systems', 'kind' => 'text', 'level' => 'recommended'],
            ] + $rating,
            'oneOf' => [['properties' => ['ratingValue'], 'level' => 'required']],
        ],

        'Product' => [
            'label' => 'Product',
            'objects' => ['brand' => 'Brand', 'offers' => 'Offer', 'aggregateRating' => 'AggregateRating'],
            'fixed' => ['url' => 'url'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'image' => ['label' => 'Images', 'kind' => 'images', 'level' => 'required', 'auto' => 'image'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'recommended', 'auto' => 'description'],
                'brand' => ['label' => 'Brand', 'kind' => 'text', 'path' => 'brand.name', 'level' => 'recommended'],
                'sku' => ['label' => 'SKU', 'kind' => 'text', 'level' => 'recommended'],
                'gtin' => ['label' => 'GTIN, EAN or ISBN', 'kind' => 'text', 'level' => 'recommended'],
                'mpn' => ['label' => 'Manufacturer’s part number', 'kind' => 'text'],
                'category' => ['label' => 'Category', 'kind' => 'text'],
                'color' => ['label' => 'Color', 'kind' => 'text'],
                'size' => ['label' => 'Size', 'kind' => 'text'],
                'material' => ['label' => 'Material', 'kind' => 'text'],
                'pattern' => ['label' => 'Pattern', 'kind' => 'text'],
                'price' => ['label' => 'Price', 'kind' => 'number', 'path' => 'offers.price', 'level' => 'required'],
                'priceCurrency' => ['label' => 'Currency', 'kind' => 'currency', 'path' => 'offers.priceCurrency', 'auto' => 'price', 'level' => 'required', 'with' => 'price'],
                'availability' => ['label' => 'Availability', 'kind' => 'choice', 'choices' => $availability, 'url' => true, 'path' => 'offers.availability', 'level' => 'recommended', 'with' => 'price'],
                'itemCondition' => ['label' => 'Condition', 'kind' => 'choice', 'choices' => ['NewCondition', 'RefurbishedCondition', 'UsedCondition', 'DamagedCondition'], 'url' => true, 'path' => 'offers.itemCondition', 'level' => 'recommended', 'with' => 'price'],
                'priceValidUntil' => ['label' => 'Price valid until', 'kind' => 'date', 'path' => 'offers.priceValidUntil', 'with' => 'price'],
                'offerUrl' => ['label' => 'Page to buy it on', 'kind' => 'url', 'path' => 'offers.url', 'auto' => 'url', 'with' => 'price'],
            ] + $rating,
        ],

        'Course' => [
            'label' => 'Course',
            'fixed' => ['url' => 'url', 'inLanguage' => 'language'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'required', 'auto' => 'description'],
                'provider' => ['label' => 'Provider', 'kind' => 'organization', 'level' => 'recommended', 'auto' => 'identity'],
            ],
        ],
        'CourseList' => [
            'label' => 'List of courses',
            'page' => 'CollectionPage',
            'main' => 'ItemList',
            'properties' => [
                'itemListElement' => ['label' => 'Courses', 'kind' => 'pages', 'level' => 'required', 'minimum' => 3],
            ],
        ],

        'Dataset' => [
            'label' => 'Dataset',
            'fixed' => ['url' => 'url', 'inLanguage' => 'language'],
            'properties' => [
                'name' => ['label' => 'Name', 'kind' => 'text', 'level' => 'required', 'auto' => 'title'],
                'description' => ['label' => 'Description', 'kind' => 'text', 'level' => 'required', 'auto' => 'text', 'minimumLength' => 50],
                'creator' => ['label' => 'Creator', 'kind' => 'organization', 'level' => 'recommended', 'auto' => 'identity'],
                'license' => ['label' => 'License', 'kind' => 'url', 'level' => 'recommended'],
                'distribution' => ['label' => 'Files', 'kind' => 'files', 'level' => 'recommended'],
                'keywords' => ['label' => 'Keywords', 'kind' => 'list', 'level' => 'recommended'],
                'identifier' => ['label' => 'Identifier, such as a DOI', 'kind' => 'text', 'level' => 'recommended'],
                'temporalCoverage' => ['label' => 'Period it covers', 'kind' => 'text', 'level' => 'recommended'],
                'spatialCoverage' => ['label' => 'Area it covers', 'kind' => 'text', 'level' => 'recommended'],
                'variableMeasured' => ['label' => 'What it measures', 'kind' => 'list', 'level' => 'recommended'],
                'version' => ['label' => 'Version', 'kind' => 'text', 'level' => 'recommended'],
                'isAccessibleForFree' => ['label' => 'Free to use', 'kind' => 'boolean', 'level' => 'recommended'],
            ],
        ],

        'AboutPage' => ['label' => 'About page', 'page' => 'AboutPage'],
        'ContactPage' => ['label' => 'Contact page', 'page' => 'ContactPage'],
        'CollectionPage' => ['label' => 'Listing page', 'page' => 'CollectionPage'],
    ],

    /** Kinds of local business, for the site's identity. */
    'businesses' => [
        'LocalBusiness' => 'Local business',
        'AutoRepair' => 'Car repair',
        'Bakery' => 'Bakery',
        'BarOrPub' => 'Bar or pub',
        'BeautySalon' => 'Beauty salon',
        'BikeStore' => 'Bicycle shop',
        'BookStore' => 'Bookshop',
        'CafeOrCoffeeShop' => 'Café',
        'ClothingStore' => 'Clothing shop',
        'Dentist' => 'Dentist',
        'Electrician' => 'Electrician',
        'FinancialService' => 'Financial service',
        'Florist' => 'Florist',
        'GroceryStore' => 'Grocery shop',
        'HairSalon' => 'Hairdresser',
        'HealthClub' => 'Gym',
        'HomeAndConstructionBusiness' => 'Home and construction',
        'Hotel' => 'Hotel',
        'InsuranceAgency' => 'Insurance agency',
        'LegalService' => 'Law firm or legal service',
        'Library' => 'Library',
        'MedicalClinic' => 'Medical clinic',
        'Pharmacy' => 'Pharmacy',
        'Plumber' => 'Plumber',
        'ProfessionalService' => 'Professional service',
        'RealEstateAgent' => 'Estate agent',
        'Restaurant' => 'Restaurant',
        'Store' => 'Shop',
        'TravelAgency' => 'Travel agency',
        'VeterinaryCare' => 'Vet',
    ],

    /**
     * Types Google no longer shows. They're left out of the page, custom structured data included, so nobody
     * maintains markup that does nothing. Some types are only retired in one use:
     * - `with`: only together with this other type;
     * - `unless`: not when the item also has this type;
     * - `where`: only with this value in a property.
     *
     * `since` is the date of Google's announcement: https://developers.google.com/search/updates
     */
    'retired' => [
        'FAQPage' => ['name' => 'FAQ', 'since' => '2026-05-08'],
        'HowTo' => ['name' => 'How-to', 'since' => '2023-09-13'],
        'SearchAction' => ['name' => 'Sitelinks search box', 'since' => '2024-11-29'],
        'ClaimReview' => ['name' => 'Fact check', 'since' => '2025-06-12'],
        'SpecialAnnouncement' => ['name' => 'Special announcement', 'since' => '2025-06-12'],
        'CourseInstance' => ['name' => 'Course info', 'since' => '2025-06-12'],
        'OccupationAggregationByEmployer' => ['name' => 'Estimated salary', 'since' => '2025-06-12'],
        'LearningResource' => ['name' => 'Learning video', 'since' => '2025-06-12', 'with' => 'VideoObject'],
        'Vehicle' => ['name' => 'Vehicle listing', 'since' => '2025-06-12', 'unless' => 'Product'],
        'Car' => ['name' => 'Vehicle listing', 'since' => '2025-06-12', 'unless' => 'Product'],
        'Quiz' => ['name' => 'Practice problem', 'since' => '2025-11-05', 'where' => ['learningResourceType' => 'Practice problem']],
    ],
];
