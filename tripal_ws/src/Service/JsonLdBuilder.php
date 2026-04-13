<?php

namespace Drupal\tripal_ws\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds JSON-LD @context and transforms JSON:API responses for Tripal content.
 *
 * Reads ontology term assignments from each field's settings (termIdSpace +
 * termAccession) and from the TripalEntityType config, then restructures a
 * decoded JSON:API response array into a JSON-LD document.
 */
class JsonLdBuilder {

  /**
   * Maps globally stable vocabulary prefixes to their base IRIs.
   *
   * Only externally published ontologies with canonical, stable IRI patterns
   * belong here.  Tripal-internal vocabularies (TPUB, TCONTACT, local, null,
   * internal, etc.) are NOT listed — those are resolved via Tripal's own
   * /cv/lookup/{id_space}/{accession} URL pattern in cvLookupIri().
   *
   * @var array<string, string>
   */
  protected array $vocabMap = [
    'TAXRANK'   => 'http://purl.obolibrary.org/obo/TAXRANK_',
    'OBI'       => 'http://purl.obolibrary.org/obo/OBI_',
    'NCBITaxon' => 'http://purl.obolibrary.org/obo/NCBITaxon#',
    'schema'    => 'https://schema.org/',
    'SBO'       => 'http://identifiers.org/SBO/SBO:',
    'SWO'       => 'http://www.ebi.ac.uk/swo/SWO_',
    'IAO'       => 'http://purl.obolibrary.org/obo/IAO_',
    'NCIT'      => 'http://purl.obolibrary.org/obo/NCIT_',
    'SIO'       => 'http://semanticscience.org/resource/SIO_',
    'data'      => 'http://edamontology.org/data_',
    'operation' => 'http://edamontology.org/operation_',
    'rdfs'      => 'http://www.w3.org/2000/01/rdf-schema#',
  ];

  /**
   * Drupal base fields that map cleanly to schema.org terms.
   *
   * These are hardcoded because they are identical for every Tripal entity
   * type — they come from the TripalEntity base field definitions, not from
   * Tripal's field collection config, so they carry no termIdSpace.
   *
   * @var array<string, string>
   */
  protected array $drupalBaseFieldMap = [
    'title'   => 'https://schema.org/name',
    'created' => 'https://schema.org/dateCreated',
    'changed' => 'https://schema.org/dateModified',
  ];

  /**
   * Drupal-internal attribute keys excluded from JSON-LD output.
   *
   * These fields carry implementation details (integer IDs, revision
   * metadata, language flags) with no semantic value for linked data
   * consumers.
   *
   * @var list<string>
   */
  protected array $drupalInternalFields = [
    'drupal_internal__id',
    'drupal_internal__revision_id',
    'default_langcode',
    'revision_translation_affected',
  ];

  /**
   * Constructs a JsonLdBuilder.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory, used to load TripalEntityType config.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $fieldManager
   *   The entity field manager, used to load field definitions per bundle.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack, used to build the site-local vocab base IRI.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityFieldManagerInterface $fieldManager,
    protected RequestStack $requestStack,
  ) {}

  /**
   * Returns the full IRI for a Tripal content type bundle's @type.
   *
   * Reads termIdSpace + termAccession from the tripal.content_type.{bundle}
   * config entity and resolves them against the vocab map.
   *
   * @param string $bundle
   *   The Tripal entity bundle machine name (e.g. 'organism').
   *
   * @return string|null
   *   The fully expanded IRI, or NULL if it cannot be determined.
   */
  public function getBundleTypeIri(string $bundle): ?string {
    $config = $this->configFactory->get('tripal.content_type.' . $bundle);
    $id_space  = $config->get('termIdSpace');
    $accession = $config->get('termAccession');
    if (!$id_space || !$accession) {
      return NULL;
    }
    return $this->termToIri($id_space, $accession)
      ?? $this->cvLookupIri($id_space, $accession);
  }

  /**
   * Builds a JSON-LD @context array for a Tripal bundle.
   *
   * The returned array contains:
   * - Vocabulary prefix definitions (e.g. "TAXRANK" => "http://…/TAXRANK_").
   * - Per-field mappings from the Drupal field name to {"@id": "<full IRI>"}.
   *
   * Fields using the 'local' namespace (no resolvable IRI) are omitted.
   *
   * @param string $bundle
   *   The Tripal entity bundle machine name.
   *
   * @return array
   *   A JSON-LD @context array, ready for json_encode().
   */
  public function buildContext(string $bundle): array {
    $field_mappings = [];
    $used_prefixes  = [];

    // --- Drupal base fields -------------------------------------------------
    // These are the same for every Tripal entity type and have no termIdSpace,
    // so they are mapped statically to schema.org terms here.
    foreach ($this->drupalBaseFieldMap as $field_name => $iri) {
      $field_mappings[$field_name] = ['@id' => $iri];
    }
    // schema prefix is always needed because of the base field mappings above
    // and likely by bundle fields too (e.g. schema:description).
    $used_prefixes['schema'] = TRUE;

    // --- Bundle-specific fields ---------------------------------------------
    $field_definitions = $this->fieldManager->getFieldDefinitions('tripal_entity', $bundle);

    foreach ($field_definitions as $field_name => $definition) {
      $settings  = $definition->getSettings();
      $id_space  = $settings['termIdSpace']  ?? NULL;
      $accession = $settings['termAccession'] ?? NULL;

      if (!$id_space || !$accession) {
        // No term assigned at all — @vocab will cover these fields.
        continue;
      }

      // Try the external vocab map first.  If the id-space is not a globally
      // published ontology (e.g. TPUB, local, internal, TCONTACT), fall back
      // to Tripal's cv/lookup URL pattern, which is consistent with how
      // Tripal itself exposes these terms on-site.
      $iri = $this->termToIri($id_space, $accession);
      if ($iri !== NULL) {
        $field_mappings[$field_name] = ['@id' => $iri];
        $used_prefixes[$id_space]    = TRUE;
      }
      else {
        $field_mappings[$field_name] = ['@id' => $this->cvLookupIri($id_space, $accession)];
      }
    }

    // --- Assemble context ---------------------------------------------------
    // @vocab provides a catch-all so any field not explicitly mapped above
    // (e.g. site-specific fields with no term assignment at all) still
    // resolves to a site-local IRI rather than being silently dropped by
    // a JSON-LD processor.
    // @vocab catch-all for fields with no term assignment at all.
    $request  = $this->requestStack->getCurrentRequest();
    $host     = $request ? $request->getSchemeAndHttpHost() : '';
    $prefixes = ['@vocab' => $host . '/vocab/'];
    foreach (array_keys($used_prefixes) as $prefix) {
      if (!empty($this->vocabMap[$prefix])) {
        $prefixes[$prefix] = $this->vocabMap[$prefix];
      }
    }

    // Explicit field mappings follow and take precedence over @vocab.
    return array_merge($prefixes, $field_mappings);
  }

  /**
   * Builds a site-local IRI using Tripal's cv/lookup URL pattern.
   *
   * Tripal defines a URL prefix of "cv/lookup/{id_space}/{accession}" for
   * vocabularies it manages internally (TPUB, TCONTACT, local, null, etc.).
   * This method resolves that relative pattern against the current site host,
   * producing a fully absolute, dereferenceable IRI consistent with how
   * Tripal itself exposes these controlled vocabulary terms.
   *
   * @param string $id_space
   *   The vocabulary ID-space (e.g. 'TPUB', 'local', 'internal').
   * @param string $accession
   *   The term accession within that vocabulary (e.g. '0000002').
   *
   * @return string
   *   Absolute IRI, e.g. 'https://example.com/cv/lookup/TPUB/0000002'.
   */
  protected function cvLookupIri(string $id_space, string $accession): string {
    $request = $this->requestStack->getCurrentRequest();
    $host    = $request ? $request->getSchemeAndHttpHost() : '';
    return $host . '/cv/lookup/' . $id_space . '/' . $accession;
  }

  /**
   * Transforms a decoded JSON:API response array into a JSON-LD document.
   *
   * Supports both single-resource responses (data is a keyed array) and
   * collection responses (data is a list).  The original $response array is
   * replaced in-place with the JSON-LD representation.
   *
   * Single resource output:
   * @code
   * {
   *   "@context": { … },
   *   "@id": "https://example.com/jsonapi/tripal_entity/organism/<uuid>",
   *   "@type": "http://purl.obolibrary.org/obo/OBI_0100026",
   *   "organism_genus": "Oryza",
   *   …
   * }
   * @endcode
   *
   * Collection output:
   * @code
   * {
   *   "@context": { … },
   *   "@graph": [ { "@id": "…", "@type": "…", … }, … ]
   * }
   * @endcode
   *
   * @param array $response
   *   Decoded JSON:API response (passed by reference, will be replaced).
   * @param string $bundle
   *   The Tripal entity bundle machine name.
   */
  public function transformResponse(array &$response, string $bundle): void {
    $data = $response['data'] ?? NULL;
    if ($data === NULL) {
      return;
    }

    $context  = $this->buildContext($bundle);
    $type_iri = $this->getBundleTypeIri($bundle);

    // Single resource: data has a 'type' key directly.
    if (isset($data['type'])) {
      $node     = $this->itemToJsonLd($data, $type_iri);
      $response = ['@context' => $context] + $node;
      return;
    }

    // Collection: data is a list of resource objects.
    if (is_array($data)) {
      $graph = [];
      foreach ($data as $item) {
        $graph[] = $this->itemToJsonLd($item, $type_iri);
      }
      $response = [
        '@context' => $context,
        '@graph'   => $graph,
      ];
    }
  }

  /**
   * Converts a single JSON:API resource object into a JSON-LD node array.
   *
   * @param array $item
   *   One JSON:API resource object (with 'id', 'type', 'attributes', etc.).
   * @param string|null $type_iri
   *   The fully expanded IRI for the entity's @type, or NULL.
   *
   * @return array
   *   A JSON-LD node array.
   */
  protected function itemToJsonLd(array $item, ?string $type_iri): array {
    $node = [];

    // @id: prefer the self-link if present; fall back to the UUID.
    $node['@id'] = $item['links']['self']['href']
      ?? $item['id']
      ?? NULL;

    if ($type_iri) {
      $node['@type'] = $type_iri;
    }

    // Flatten attributes into the top-level node, unwrapping Tripal storage
    // record objects into plain literal values where possible.
    // Drupal-internal fields (integer IDs, revision flags, etc.) are excluded
    // as they carry no semantic meaning for linked data consumers.
    foreach ($item['attributes'] ?? [] as $key => $value) {
      if (in_array($key, $this->drupalInternalFields, TRUE)) {
        continue;
      }
      $node[$key] = $this->unwrapFieldValue($value);
    }

    // Represent relationships as compact references (id + type).
    foreach ($item['relationships'] ?? [] as $rel_name => $rel_data) {
      if (array_key_exists('data', $rel_data) && $rel_data['data'] !== NULL) {
        $node[$rel_name] = $rel_data['data'];
      }
    }

    return $node;
  }

  /**
   * Unwraps a Tripal field attribute value into a plain JSON-LD-compatible value.
   *
   * Tripal stores field data as associative record arrays that carry internal
   * metadata (record_id, prop_id, etc.) alongside the semantic value.  A
   * JSON-LD processor does not understand these structures — it needs plain
   * literals or proper value objects.  This method extracts the `value` key
   * when it is present, leaving complex objects that have no single `value`
   * key unchanged for later handling.
   *
   * Handled patterns:
   * - Associative array with a `value` key → returns $array['value'] directly.
   * - Sequential list where every item has a `value` key → returns a list of
   *   those values (preserving cardinality).
   * - NULL, scalars, empty arrays, or complex objects without a `value` key →
   *   returned as-is.
   *
   * @param mixed $value
   *   The raw attribute value from the JSON:API response.
   *
   * @return mixed
   *   The unwrapped literal value, or the original value if no unwrapping
   *   was possible.
   */
  protected function unwrapFieldValue(mixed $value): mixed {
    if ($value === NULL || !is_array($value)) {
      return $value;
    }

    // Single Tripal field record: {"record_id": N, "value": "...", ...}
    if (array_key_exists('value', $value)) {
      return $value['value'];
    }

    // List of Tripal field records — unwrap only if every item carries a
    // `value` key so we don't silently discard complex embedded objects.
    if (array_is_list($value) && !empty($value)) {
      $all_have_value = array_reduce(
        $value,
        fn($carry, $item) => $carry && is_array($item) && array_key_exists('value', $item),
        TRUE,
      );
      if ($all_have_value) {
        return array_map(fn($item) => $item['value'], $value);
      }
    }

    return $value;
  }

  /**
   * Expands a vocabulary ID-space and accession into a full IRI.
   *
   * @param string $id_space
   *   The vocabulary prefix (e.g. 'TAXRANK', 'schema').
   * @param string $accession
   *   The term accession within that vocabulary (e.g. '0000005').
   *
   * @return string|null
   *   The full IRI string, or NULL if the prefix is unknown or has no base.
   */
  public function termToIri(string $id_space, string $accession): ?string {
    if (!array_key_exists($id_space, $this->vocabMap)) {
      return NULL;
    }
    $base = $this->vocabMap[$id_space];
    if ($base === NULL) {
      return NULL;
    }
    return $base . $accession;
  }

}
