<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf;

use Callismart\PhpPdf\Writer\PdfName;
use Callismart\PhpPdf\Writer\PdfString;

/**
 * Document metadata written both to the classic Info dictionary and to an
 * XMP packet (Dublin Core, XMP Basic, PDF, XMP Rights and XMP Media
 * Management schemas, plus arbitrary custom properties).
 */
final class Metadata {
	public const PRODUCER = 'Callismart PHP-PDF';

	private ?string $title = null;
	/** @var list<string> */
	private array $authors = [];
	private ?string $subject = null;
	/** @var list<string> */
	private array $keywords = [];
	private ?string $creator = null;
	private string $producer = self::PRODUCER;
	private ?string $language = null;
	private ?\DateTimeInterface $created = null;
	private ?\DateTimeInterface $modified = null;
	private ?string $copyright = null;
	private ?string $copyrightUrl = null;
	private ?bool $marked = null;
	private ?string $trapped = null;
	private string $documentId;
	/** @var array<string,string> */
	private array $custom = [];
	/** When the document was produced: dates left unset use it, so Info and XMP agree. */
	private ?\DateTimeImmutable $now = null;

	public function __construct() {
		$this->documentId = self::uuid();
	}

	public function setTitle( string $title ) : self {
		$this->title = $title;
		return $this;
	}

	public function title() : ?string {
		return $this->title;
	}

	/** One or more authors. */
	public function setAuthor( string ...$authors ) : self {
		$this->authors = array_values( array_filter( array_map( 'trim', $authors ), fn ( $a ) => '' !== $a ) );
		return $this;
	}

	/** @return list<string> */
	public function authors() : array {
		return $this->authors;
	}

	public function setSubject( string $subject ) : self {
		$this->subject = $subject;
		return $this;
	}

	public function subject() : ?string {
		return $this->subject;
	}

	/** @param string|list<string> $keywords comma separated or a list */
	public function setKeywords( string|array $keywords ) : self {
		$list = is_array( $keywords ) ? $keywords : explode( ',', $keywords );
		$this->keywords = array_values( array_filter( array_map( 'trim', $list ), fn ( $k ) => '' !== $k ) );
		return $this;
	}

	public function addKeyword( string ...$keywords ) : self {
		foreach ( $keywords as $k ) {
			if ( '' !== trim( $k ) ) {
				$this->keywords[] = trim( $k );
			}
		}
		return $this;
	}

	/** @return list<string> */
	public function keywords() : array {
		return $this->keywords;
	}

	/** The application that created the original content. */
	public function creator() : ?string {
		return $this->creator;
	}

	public function setCreator( string $creator ) : self {
		$this->creator = $creator;
		return $this;
	}

	public function setProducer( string $producer ) : self {
		$this->producer = $producer;
		return $this;
	}

	/** BCP 47 language tag, e.g. "en-GB". Also sets the catalog /Lang. */
	public function setLanguage( string $lang ) : self {
		$this->language = $lang;
		return $this;
	}

	public function language() : ?string {
		return $this->language;
	}

	public function setCreationDate( \DateTimeInterface|string $date ) : self {
		$this->created = is_string( $date ) ? new \DateTimeImmutable( $date ) : $date;
		return $this;
	}

	public function setModificationDate( \DateTimeInterface|string $date ) : self {
		$this->modified = is_string( $date ) ? new \DateTimeImmutable( $date ) : $date;
		return $this;
	}

	public function setCopyright( string $notice, ?string $url = null ) : self {
		$this->copyright = $notice;
		$this->copyrightUrl = $url;
		return $this;
	}

	/** "True", "False" or "Unknown" trapping state for prepress workflows. */
	public function setTrapped( bool|string $trapped ) : self {
		$this->trapped = is_bool( $trapped ) ? ( $trapped ? 'True' : 'False' ) : ucfirst( strtolower( $trapped ) );
		return $this;
	}

	public function setDocumentId( string $uuid ) : self {
		$this->documentId = $uuid;
		return $this;
	}

	/** Arbitrary custom property (written to Info and XMP). */
	public function set( string $key, string|int|float|bool|\Stringable $value ) : self {
		$key = preg_replace( '/[^A-Za-z0-9_]/', '', $key ) ?? '';
		if ( '' === $key ) {
			throw new Exception\PdfException( 'Custom metadata keys need at least one alphanumeric character' );
		}
		$this->custom[$key] = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value;
		return $this;
	}

	public function get( string $key ) : ?string {
		return $this->custom[$key] ?? null;
	}

	/** @return array<string,string> */
	public function custom() : array {
		return $this->custom;
	}

	/** @param array<string,mixed> $values bulk assignment, keys like title/author/subject/keywords or custom ones */
	public function fill( array $values ) : self {
		foreach ( $values as $k => $v ) {
			match ( strtolower( (string) $k ) ) {
				'title' => $this->setTitle( (string) $v ),
				'author', 'authors' => $this->setAuthor( ...(array) $v ),
				'subject', 'description' => $this->setSubject( (string) $v ),
				'keywords' => $this->setKeywords( $v ),
				'creator' => $this->setCreator( (string) $v ),
				'producer' => $this->setProducer( (string) $v ),
				'language', 'lang' => $this->setLanguage( (string) $v ),
				'copyright' => $this->setCopyright( (string) $v ),
				'created', 'creationdate' => $this->setCreationDate( $v ),
				'modified', 'moddate' => $this->setModificationDate( $v ),
				default => $this->set( (string) $k, $v ),
			};
		}
		return $this;
	}

	public function documentId() : string {
		return $this->documentId;
	}

	// ------------------------------------------------------------------

	/** @return array<string,mixed> */
	public function infoDictionary() : array {
		$now = $this->now();
		$info = [
			'Title' => null !== $this->title ? PdfString::text( $this->title ) : null,
			'Author' => $this->authors ? PdfString::text( implode( '; ', $this->authors ) ) : null,
			'Subject' => null !== $this->subject ? PdfString::text( $this->subject ) : null,
			'Keywords' => $this->keywords ? PdfString::text( implode( ', ', $this->keywords ) ) : null,
			'Creator' => null !== $this->creator ? PdfString::text( $this->creator ) : null,
			'Producer' => PdfString::text( $this->producer ),
			'CreationDate' => PdfString::text( self::pdfDate( $this->created ?? $now ) ),
			'ModDate' => PdfString::text( self::pdfDate( $this->modified ?? $this->created ?? $now ) ),
			'Trapped' => null !== $this->trapped ? new PdfName( $this->trapped ) : null,
		];
		foreach ( $this->custom as $k => $v ) {
			if ( ! isset( $info[$k] ) ) {
				$info[$k] = PdfString::text( $v );
			}
		}
		return array_filter( $info, fn ( $v ) => null !== $v );
	}

	public static function pdfDate( \DateTimeInterface $d ) : string {
		$offset = $d->format( 'P' );
		$tz = '+00:00' === $offset ? 'Z' : str_replace( ':', "'", $offset ) . "'";
		return 'D:' . $d->format( 'YmdHis' ) . $tz;
	}

	/** Creation and modification dates, the same for every output. */
	private function now() : \DateTimeImmutable {
		// whole seconds: PDF dates have no fractions, and XMP must match them
		return $this->now ??= new \DateTimeImmutable( '@' . time() );
	}

	/**
	 * XMP metadata packet.
	 *
	 * @param array{int,string}|null $pdfa PDF/A part and conformance level ([2, 'B']):
	 *                                     adds the identification and the schemas PDF/A asks for
	 */
	public function xmp( ?array $pdfa = null ) : string {
		$now = $this->now();
		$created = self::xmpDate( $this->created ?? $now );
		$modified = self::xmpDate( $this->modified ?? $this->created ?? $now );
		$e = fn ( string $s ) : string => htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$lang = null !== $this->language ? $e( $this->language ) : 'x-default';

		$dc = '';
		if ( null !== $this->title ) {
			$dc .= "<dc:title><rdf:Alt><rdf:li xml:lang=\"x-default\">{$e( $this->title )}</rdf:li></rdf:Alt></dc:title>\n";
		}
		if ( $this->authors ) {
			// PDF/A: dc:creator has one entry, equal to the Info Author
			$authors = null !== $pdfa ? [implode( '; ', $this->authors )] : $this->authors;
			$dc .= '<dc:creator><rdf:Seq>' . implode( '', array_map( fn ( $a ) => "<rdf:li>{$e( $a )}</rdf:li>", $authors ) ) . "</rdf:Seq></dc:creator>\n";
		}
		if ( null !== $this->subject ) {
			$dc .= "<dc:description><rdf:Alt><rdf:li xml:lang=\"x-default\">{$e( $this->subject )}</rdf:li></rdf:Alt></dc:description>\n";
		}
		if ( $this->keywords ) {
			$dc .= '<dc:subject><rdf:Bag>' . implode( '', array_map( fn ( $k ) => "<rdf:li>{$e( $k )}</rdf:li>", $this->keywords ) ) . "</rdf:Bag></dc:subject>\n";
		}
		if ( null !== $this->language ) {
			$dc .= "<dc:language><rdf:Bag><rdf:li>{$lang}</rdf:li></rdf:Bag></dc:language>\n";
		}
		if ( null !== $this->copyright ) {
			$dc .= "<dc:rights><rdf:Alt><rdf:li xml:lang=\"x-default\">{$e( $this->copyright )}</rdf:li></rdf:Alt></dc:rights>\n";
		}
		$dc .= "<dc:format>application/pdf</dc:format>\n";

		$rights = '';
		if ( null !== $this->copyright ) {
			$rights = "<xmpRights:Marked>True</xmpRights:Marked>\n";
			if ( null !== $this->copyrightUrl ) {
				$rights .= "<xmpRights:WebStatement>{$e( $this->copyrightUrl )}</xmpRights:WebStatement>\n";
			}
		}
		$custom = '';
		foreach ( $this->custom as $k => $v ) {
			$custom .= "<pdfx:{$k}>{$e( $v )}</pdfx:{$k}>\n";
		}
		$creatorTool = null !== $this->creator ? "<xmp:CreatorTool>{$e( $this->creator )}</xmp:CreatorTool>\n" : '';
		$keywords = $this->keywords ? "<pdf:Keywords>{$e( implode( ', ', $this->keywords ) )}</pdf:Keywords>\n" : '';
		$trapped = null !== $this->trapped ? "<pdf:Trapped>{$e( $this->trapped )}</pdf:Trapped>\n" : '';
		$instance = self::uuid();
		$pdfaId = '';
		if ( null !== $pdfa ) {
			$pdfaId = "<pdfaid:part>{$pdfa[0]}</pdfaid:part>\n<pdfaid:conformance>{$pdfa[1]}</pdfaid:conformance>\n";
			$pdfaId .= $this->extensionSchema( $e );
		}

		return <<<XMP
<?xpacket begin="\u{FEFF}" id="W5M0MpCehiHzreSzNTczkc9d"?>
<x:xmpmeta xmlns:x="adobe:ns:meta/" x:xmptk="{$e( $this->producer )}">
<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">
<rdf:Description rdf:about=""
 xmlns:dc="http://purl.org/dc/elements/1.1/"
 xmlns:xmp="http://ns.adobe.com/xap/1.0/"
 xmlns:pdf="http://ns.adobe.com/pdf/1.3/"
 xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/"
 xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/"
 xmlns:pdfx="http://ns.adobe.com/pdfx/1.3/"
 xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/"
 xmlns:pdfaExtension="http://www.aiim.org/pdfa/ns/extension/"
 xmlns:pdfaSchema="http://www.aiim.org/pdfa/ns/schema#"
 xmlns:pdfaProperty="http://www.aiim.org/pdfa/ns/property#">
{$pdfaId}{$dc}<xmp:CreateDate>{$created}</xmp:CreateDate>
<xmp:ModifyDate>{$modified}</xmp:ModifyDate>
<xmp:MetadataDate>{$modified}</xmp:MetadataDate>
{$creatorTool}<pdf:Producer>{$e( $this->producer )}</pdf:Producer>
{$keywords}{$trapped}<xmpMM:DocumentID>uuid:{$this->documentId}</xmpMM:DocumentID>
<xmpMM:InstanceID>uuid:{$instance}</xmpMM:InstanceID>
{$rights}{$custom}</rdf:Description>
</rdf:RDF>
</x:xmpmeta>
<?xpacket end="w"?>
XMP;
	}

	/**
	 * PDF/A only accepts XMP properties from the standard schemas, unless
	 * the file describes the others: the custom properties live in the pdfx
	 * namespace.
	 */
	private function extensionSchema( \Closure $e ) : string {
		if ( ! $this->custom ) {
			return '';
		}
		$props = '';
		foreach ( array_keys( $this->custom ) as $k ) {
			$props .= "<rdf:li rdf:parseType=\"Resource\"><pdfaProperty:name>{$e( (string) $k )}</pdfaProperty:name>"
				. '<pdfaProperty:valueType>Text</pdfaProperty:valueType><pdfaProperty:category>external</pdfaProperty:category>'
				. "<pdfaProperty:description>Custom property {$e( (string) $k )}</pdfaProperty:description></rdf:li>\n";
		}
		return "<pdfaExtension:schemas><rdf:Bag><rdf:li rdf:parseType=\"Resource\">\n"
			. "<pdfaSchema:schema>Custom document properties</pdfaSchema:schema>\n"
			. "<pdfaSchema:namespaceURI>http://ns.adobe.com/pdfx/1.3/</pdfaSchema:namespaceURI>\n"
			. "<pdfaSchema:prefix>pdfx</pdfaSchema:prefix>\n"
			. "<pdfaSchema:property><rdf:Seq>\n{$props}</rdf:Seq></pdfaSchema:property>\n"
			. "</rdf:li></rdf:Bag></pdfaExtension:schemas>\n";
	}

	/** An XMP date with the same precision as the PDF date. */
	private static function xmpDate( \DateTimeInterface $d ) : string {
		$offset = $d->format( 'P' );
		return $d->format( 'Y-m-d\TH:i:s' ) . ( '+00:00' === $offset ? 'Z' : $offset );
	}

	private static function uuid() : string {
		$b = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0F ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3F ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}
}
