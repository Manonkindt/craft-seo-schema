<?php

namespace manonkindt\seoschema\schema;

use Craft;

/**
 * The schema.org types the plugin knows, with their properties.
 *
 * Properties are flat dotted paths (`jobLocation.address.addressCountry`);
 * `nodes` says which schema type each nested object gets. `required` and
 * `recommended` follow Google's rich result documentation.
 *
 * Property kinds:
 * - text, html, url, number, boolean
 * - date (ISO 8601 date or date-time), duration (minutes or ISO 8601, e.g. PT20M)
 * - image (asset field, asset id or URL)
 * - enum (fixed options)
 * - list (one item per line, or a JSON array)
 * - steps (one step per line → HowToStep)
 * - faq (blocks separated by an empty line: question on the first line, answer below; or a JSON array)
 * - organization (the site's organization when left empty)
 */
class Catalog
{
    private static ?array $types = null;

    /**
     * @return array<string, array{label: string, google: ?string, nodes: array, properties: array}>
     */
    public static function types(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }

        $t = fn(string $s) => Craft::t('seo-schema', $s);

        $address = fn(string $prefix, bool $required = false) => [
            "$prefix.streetAddress" => ['label' => $t('Street and number'), 'kind' => 'text'],
            "$prefix.postalCode" => ['label' => $t('Postal code'), 'kind' => 'text'],
            "$prefix.addressLocality" => ['label' => $t('City'), 'kind' => 'text', 'required' => $required],
            "$prefix.addressRegion" => ['label' => $t('Region / province'), 'kind' => 'text'],
            "$prefix.addressCountry" => ['label' => $t('Country (code, e.g. BE)'), 'kind' => 'text', 'required' => $required, 'default' => ''],
        ];

        $article = [
            'google' => 'https://developers.google.com/search/docs/appearance/structured-data/article',
            'nodes' => ['author' => 'Person'],
            'properties' => [
                'headline' => ['label' => $t('Headline'), 'kind' => 'text', 'recommended' => true, 'default' => '{title}'],
                'description' => ['label' => $t('Description'), 'kind' => 'text', 'default' => '{seo.getDescription()}'],
                'image' => ['label' => $t('Image'), 'kind' => 'image', 'recommended' => true, 'default' => '{seo.getOgImage().url ?? ""}'],
                'datePublished' => ['label' => $t('Date published'), 'kind' => 'date', 'recommended' => true, 'default' => '{postDate|date("c")}'],
                'dateModified' => ['label' => $t('Date modified'), 'kind' => 'date', 'recommended' => true, 'default' => '{dateUpdated|date("c")}'],
                'author.name' => ['label' => $t('Author'), 'kind' => 'text', 'recommended' => true, 'default' => '{author.fullName ?? ""}'],
                'author.url' => ['label' => $t('Author URL'), 'kind' => 'url'],
                'publisher' => ['label' => $t('Publisher'), 'kind' => 'organization'],
            ],
        ];

        $offer = fn(string $prefix) => [
            "$prefix.price" => ['label' => $t('Price'), 'kind' => 'number'],
            "$prefix.priceCurrency" => ['label' => $t('Currency (e.g. EUR)'), 'kind' => 'text', 'default' => 'EUR'],
            "$prefix.availability" => ['label' => $t('Availability'), 'kind' => 'enum', 'options' => [
                'https://schema.org/InStock' => $t('In stock'),
                'https://schema.org/OutOfStock' => $t('Out of stock'),
                'https://schema.org/PreOrder' => $t('Pre-order'),
                'https://schema.org/SoldOut' => $t('Sold out'),
            ]],
            "$prefix.url" => ['label' => $t('Offer URL'), 'kind' => 'url', 'default' => '{url}'],
            "$prefix.validFrom" => ['label' => $t('Valid from'), 'kind' => 'date'],
        ];

        return self::$types = [
            'Article' => ['label' => $t('Article')] + $article,
            'BlogPosting' => ['label' => $t('Blog post')] + $article,
            'NewsArticle' => ['label' => $t('News article')] + $article,

            'JobPosting' => [
                'label' => $t('Job posting'),
                'google' => 'https://developers.google.com/search/docs/appearance/structured-data/job-posting',
                'nodes' => [
                    'jobLocation' => 'Place',
                    'jobLocation.address' => 'PostalAddress',
                    'baseSalary' => 'MonetaryAmount',
                    'baseSalary.value' => 'QuantitativeValue',
                ],
                'properties' => [
                    'title' => ['label' => $t('Job title'), 'kind' => 'text', 'required' => true, 'default' => '{title}'],
                    'description' => ['label' => $t('Full job description (HTML allowed)'), 'kind' => 'html', 'required' => true],
                    'datePosted' => ['label' => $t('Date posted'), 'kind' => 'date', 'required' => true, 'default' => '{postDate|date("c")}'],
                    'validThrough' => ['label' => $t('Valid through'), 'kind' => 'date', 'recommended' => true, 'default' => '{expiryDate ? expiryDate|date("c") : ""}'],
                    'employmentType' => ['label' => $t('Employment type'), 'kind' => 'enum', 'recommended' => true, 'options' => [
                        'FULL_TIME' => $t('Full-time'),
                        'PART_TIME' => $t('Part-time'),
                        'CONTRACTOR' => $t('Contractor / freelance'),
                        'TEMPORARY' => $t('Temporary'),
                        'INTERN' => $t('Internship'),
                        'VOLUNTEER' => $t('Volunteer'),
                        'OTHER' => $t('Other'),
                    ]],
                    'hiringOrganization' => ['label' => $t('Hiring organization'), 'kind' => 'organization', 'required' => true],
                    'jobLocationType' => ['label' => $t('Remote job'), 'kind' => 'enum', 'options' => [
                        'TELECOMMUTE' => $t('Fully remote'),
                    ]],
                    'applicantLocationRequirements.name' => ['label' => $t('Remote: allowed country'), 'kind' => 'text'],
                ] + $address('jobLocation.address', true) + [
                    'baseSalary.currency' => ['label' => $t('Salary currency'), 'kind' => 'text', 'recommended' => true, 'default' => 'EUR'],
                    'baseSalary.value.minValue' => ['label' => $t('Salary from'), 'kind' => 'number', 'recommended' => true],
                    'baseSalary.value.maxValue' => ['label' => $t('Salary to'), 'kind' => 'number'],
                    'baseSalary.value.unitText' => ['label' => $t('Salary per'), 'kind' => 'enum', 'options' => [
                        'HOUR' => $t('Hour'), 'DAY' => $t('Day'), 'WEEK' => $t('Week'), 'MONTH' => $t('Month'), 'YEAR' => $t('Year'),
                    ]],
                    'directApply' => ['label' => $t('Apply directly on this page'), 'kind' => 'boolean'],
                ],
            ],

            'Recipe' => [
                'label' => $t('Recipe'),
                'google' => 'https://developers.google.com/search/docs/appearance/structured-data/recipe',
                'nodes' => ['author' => 'Person', 'nutrition' => 'NutritionInformation'],
                'properties' => [
                    'name' => ['label' => $t('Name'), 'kind' => 'text', 'required' => true, 'default' => '{title}'],
                    'image' => ['label' => $t('Image'), 'kind' => 'image', 'required' => true, 'default' => '{seo.getOgImage().url ?? ""}'],
                    'description' => ['label' => $t('Description'), 'kind' => 'text', 'recommended' => true, 'default' => '{seo.getDescription()}'],
                    'author.name' => ['label' => $t('Author'), 'kind' => 'text', 'recommended' => true],
                    'datePublished' => ['label' => $t('Date published'), 'kind' => 'date', 'recommended' => true, 'default' => '{postDate|date("c")}'],
                    'prepTime' => ['label' => $t('Preparation time (minutes)'), 'kind' => 'duration', 'recommended' => true],
                    'cookTime' => ['label' => $t('Cooking time (minutes)'), 'kind' => 'duration', 'recommended' => true],
                    'totalTime' => ['label' => $t('Total time (minutes)'), 'kind' => 'duration'],
                    'recipeYield' => ['label' => $t('Yield (e.g. 4 servings)'), 'kind' => 'text', 'recommended' => true],
                    'recipeCategory' => ['label' => $t('Category (e.g. dessert)'), 'kind' => 'text', 'recommended' => true],
                    'recipeCuisine' => ['label' => $t('Cuisine (e.g. Belgian)'), 'kind' => 'text', 'recommended' => true],
                    'keywords' => ['label' => $t('Keywords'), 'kind' => 'text', 'recommended' => true],
                    'recipeIngredient' => ['label' => $t('Ingredients (one per line)'), 'kind' => 'list', 'recommended' => true],
                    'recipeInstructions' => ['label' => $t('Steps (one per line)'), 'kind' => 'steps', 'recommended' => true],
                    'nutrition.calories' => ['label' => $t('Calories (e.g. 270 calories)'), 'kind' => 'text'],
                ],
            ],

            'Event' => [
                'label' => $t('Event'),
                'google' => 'https://developers.google.com/search/docs/appearance/structured-data/event',
                'nodes' => [
                    'location' => 'Place',
                    'location.address' => 'PostalAddress',
                    'offers' => 'Offer',
                    'performer' => 'PerformingGroup',
                ],
                'properties' => [
                    'name' => ['label' => $t('Name'), 'kind' => 'text', 'required' => true, 'default' => '{title}'],
                    'startDate' => ['label' => $t('Start (date and time)'), 'kind' => 'date', 'required' => true],
                    'endDate' => ['label' => $t('End (date and time)'), 'kind' => 'date', 'recommended' => true],
                    'description' => ['label' => $t('Description'), 'kind' => 'text', 'recommended' => true, 'default' => '{seo.getDescription()}'],
                    'image' => ['label' => $t('Image'), 'kind' => 'image', 'recommended' => true, 'default' => '{seo.getOgImage().url ?? ""}'],
                    'eventStatus' => ['label' => $t('Status'), 'kind' => 'enum', 'recommended' => true, 'options' => [
                        'https://schema.org/EventScheduled' => $t('Scheduled'),
                        'https://schema.org/EventPostponed' => $t('Postponed'),
                        'https://schema.org/EventRescheduled' => $t('Rescheduled'),
                        'https://schema.org/EventCancelled' => $t('Cancelled'),
                    ]],
                    'eventAttendanceMode' => ['label' => $t('Attendance'), 'kind' => 'enum', 'options' => [
                        'https://schema.org/OfflineEventAttendanceMode' => $t('On location'),
                        'https://schema.org/OnlineEventAttendanceMode' => $t('Online'),
                        'https://schema.org/MixedEventAttendanceMode' => $t('Both'),
                    ]],
                    'location.name' => ['label' => $t('Venue name'), 'kind' => 'text', 'required' => true],
                ] + $address('location.address', true) + $offer('offers') + [
                    'organizer' => ['label' => $t('Organizer'), 'kind' => 'organization', 'recommended' => true],
                    'performer.name' => ['label' => $t('Performer'), 'kind' => 'text', 'recommended' => true],
                ],
            ],

            'FAQPage' => [
                'label' => $t('FAQ page'),
                'google' => 'https://developers.google.com/search/docs/appearance/structured-data/faqpage',
                'nodes' => [],
                'properties' => [
                    'mainEntity' => ['label' => $t('Questions and answers'), 'kind' => 'faq', 'required' => true],
                ],
            ],

            'Product' => [
                'label' => $t('Product'),
                'google' => 'https://developers.google.com/search/docs/appearance/structured-data/product',
                'nodes' => ['brand' => 'Brand', 'offers' => 'Offer', 'aggregateRating' => 'AggregateRating'],
                'properties' => [
                    'name' => ['label' => $t('Name'), 'kind' => 'text', 'required' => true, 'default' => '{title}'],
                    'description' => ['label' => $t('Description'), 'kind' => 'text', 'recommended' => true, 'default' => '{seo.getDescription()}'],
                    'image' => ['label' => $t('Image'), 'kind' => 'image', 'recommended' => true, 'default' => '{seo.getOgImage().url ?? ""}'],
                    'sku' => ['label' => $t('SKU'), 'kind' => 'text'],
                    'gtin' => ['label' => $t('GTIN / EAN'), 'kind' => 'text'],
                    'brand.name' => ['label' => $t('Brand'), 'kind' => 'text', 'recommended' => true],
                ] + $offer('offers') + [
                    'aggregateRating.ratingValue' => ['label' => $t('Average rating'), 'kind' => 'number'],
                    'aggregateRating.reviewCount' => ['label' => $t('Number of reviews'), 'kind' => 'number'],
                ],
            ],
        ];
    }

    public static function type(?string $type): ?array
    {
        return $type ? (self::types()[$type] ?? null) : null;
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return array_map(fn($def) => $def['label'], self::types());
    }

    /**
     * Organization types for the site-wide organization.
     */
    public static function organizationTypes(): array
    {
        $t = fn(string $s) => Craft::t('seo-schema', $s);
        return [
            '' => $t('None'),
            'Organization' => $t('Organization'),
            'Corporation' => $t('Company'),
            'LocalBusiness' => $t('Local business'),
            'ProfessionalService' => $t('Professional service (agency, office…)'),
            'Store' => $t('Store'),
            'Restaurant' => $t('Restaurant'),
            'CafeOrCoffeeShop' => $t('Café'),
            'LodgingBusiness' => $t('Lodging'),
            'MedicalBusiness' => $t('Medical practice'),
            'SportsActivityLocation' => $t('Sports location'),
            'EducationalOrganization' => $t('School / education'),
            'NGO' => $t('Non-profit organization'),
        ];
    }

    public static function isLocalBusiness(string $type): bool
    {
        return !in_array($type, ['', 'Organization', 'Corporation', 'NGO', 'EducationalOrganization'], true);
    }
}
