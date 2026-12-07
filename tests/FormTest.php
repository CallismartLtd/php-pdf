<?php

declare( strict_types=1 );

namespace Callismart\PhpPdf\Tests;

use Callismart\PhpPdf\Document;
use Callismart\PhpPdf\Exception\PdfException;
use Callismart\PhpPdf\Form\CheckBox;
use Callismart\PhpPdf\Form\ChoiceField;
use Callismart\PhpPdf\Form\RadioGroup;
use Callismart\PhpPdf\Form\TextField;
use Callismart\PhpPdf\Html\HtmlOptions;

final class FormTest extends TestCase {
	private function form() : Document {
		$doc = Document::create()->setCompression( false );
		$doc->addPage()
			->textField( 'name', 20, 20, 80, 8, 'Ada', ['tooltip' => 'Full name', 'required' => true, 'maxLength' => 40] )
			->textField( 'notes', 20, 30, 80, 20, 'Line one and more', ['multiline' => true] )
			->checkbox( 'agree', 20, 55, 5, true )
			->radio( 'size', 'S', 20, 65, 5 )
			->radio( 'size', 'M', 30, 65, 5, true )
			->select( 'country', 20, 75, 60, 8, ['uk' => 'United Kingdom', 'ng' => 'Nigeria'], 'ng' )
			->select( 'langs', 20, 85, 60, 20, ['PHP', 'Rust', 'Go'], ['PHP', 'Go'], ['list' => true, 'multiple' => true] );
		return $doc;
	}

	public function testFieldDictionaries() : void {
		$pdf = $this->form()->output();
		$this->assertValidPdf( $pdf );
		$this->assertMatchesRegularExpression( '/\/AcroForm <<\/Fields \[(\d+ 0 R ?){6}\]\/DR <<\/Font <<\/F\d+ \d+ 0 R>>>>\/DA \(\/F\d+ 0 Tf 0 g\)>>/', $pdf );
		$this->assertStringNotContainsString( 'NeedAppearances', $pdf );

		// text: value, tooltip, required flag, maximum length
		$this->assertMatchesRegularExpression( '/\/T \(name\)\/TU \(Full name\)\/FT \/Tx\/Ff 2\/V \(Ada\)\/DV \(Ada\)\/MaxLen 40/', $pdf );
		$this->assertMatchesRegularExpression( '/\/T \(notes\)\/FT \/Tx\/Ff 4096/', $pdf );
		// check box: on state and appearance states
		$this->assertMatchesRegularExpression( '/\/T \(agree\)\/FT \/Btn\/V \/Yes\/DV \/Yes.*\/AP <<\/N <<\/Yes \d+ 0 R\/Off \d+ 0 R>>>>\/AS \/Yes/', $pdf );
		// radio group: a parent with two kids, radio + no-toggle-off flags
		$this->assertMatchesRegularExpression( '/\/T \(size\)\/FT \/Btn\/Ff 49152\/V \/M\/DV \/M\/Kids \[\d+ 0 R \d+ 0 R\]/', $pdf );
		$this->assertMatchesRegularExpression( '/\/Parent \d+ 0 R.*\/AP <<\/N <<\/M \d+ 0 R\/Off \d+ 0 R>>>>\/AS \/M/', $pdf );
		// choices: combo flag and options; list box with indices
		$this->assertStringContainsString( '/T (country)/FT /Ch/Ff 131072/Opt [[(uk) (United Kingdom)] [(ng) (Nigeria)]]/V (ng)', $pdf );
		$this->assertStringContainsString( '/T (langs)/FT /Ch/Ff 2097152/Opt [(PHP) (Rust) (Go)]/V [(PHP) (Go)]/DV [(PHP) (Go)]/I [0 2]', $pdf );
		// widgets are printable and have appearance streams
		$this->assertSame( 7, preg_match_all( '/\/Subtype \/Widget/', $pdf ) );
		$this->assertSame( 7, preg_match_all( '/\/Subtype \/Widget[^\n]*\/F 4/', $pdf ) );
		$this->assertStringContainsString( '/Tx BMC', $pdf );
		$this->assertStringContainsString( '(Ada) Tj', $pdf );
	}

	public function testValuesCanBeChangedBeforeOutput() : void {
		$doc = $this->form();
		$name = $doc->field( 'name' );
		$this->assertInstanceOf( TextField::class, $name );
		$name->value = 'Grace';
		$agree = $doc->field( 'agree' );
		$this->assertInstanceOf( CheckBox::class, $agree );
		$agree->checked = false;
		$this->assertInstanceOf( RadioGroup::class, $doc->field( 'size' ) );
		$this->assertInstanceOf( ChoiceField::class, $doc->field( 'country' ) );
		$pdf = $doc->output();
		$this->assertStringContainsString( '/V (Grace)', $pdf );
		$this->assertMatchesRegularExpression( '/\/T \(agree\)\/FT \/Btn\/V \/Off/', $pdf );
	}

	public function testInvalidFields() : void {
		$cases = [
			'already exists' => static fn () => Document::create()->addPage()->textField( 'a', 0, 0, 10, 5 )->checkbox( 'a', 0, 10, 5 ),
			'without dots' => static fn () => Document::create()->addPage()->textField( 'a.b', 0, 0, 10, 5 ),
			'Unknown option' => static fn () => Document::create()->addPage()->textField( 'a', 0, 0, 10, 5, '', ['colour' => 'red'] ),
			'not one of the choices' => static fn () => Document::create()->addPage()->select( 'c', 0, 0, 10, 5, ['a', 'b'], 'z' ),
			'not a radio group' => static fn () => Document::create()->addPage()->checkbox( 'r', 0, 0, 5 )->radio( 'r', 'x', 0, 10, 5 ),
			"value 'x'" => static fn () => Document::create()->addPage()->radio( 'r', 'x', 0, 0, 5 )->radio( 'r', 'x', 0, 10, 5 ),
			'positive width' => static fn () => Document::create()->addPage()->textField( 'a', 0, 0, 0, 5 ),
		];
		foreach ( $cases as $message => $make ) {
			try {
				$make();
				$this->fail( "No exception for: {$message}" );
			} catch ( PdfException $e ) {
				$this->assertStringContainsString( $message, $e->getMessage() );
			}
		}
	}

	public function testHtmlFormControlsBecomeFields() : void {
		$doc = Document::create();
		$doc->html( '<form>'
			. '<input type="text" name="name" value="Ada" maxlength="20" required>'
			. '<input type="password" name="pin" value="1234">'
			. '<textarea name="about">Hello</textarea>'
			. '<select name="country"><option value="uk">UK</option><option value="ng" selected>Nigeria</option></select>'
			. '<select name="tags" multiple><option selected>a</option><option>b</option></select>'
			. '<input type="checkbox" name="news" value="weekly" checked>'
			. '<input type="checkbox" name="news">'
			. '<input type="radio" name="plan" value="free"><input type="radio" name="plan" value="pro" checked>'
			. '<input type="submit" value="Send">'
			. '</form>', HtmlOptions::create()->forms() );
		$fields = $doc->fields();
		$this->assertSame( ['name', 'pin', 'about', 'country', 'tags', 'news', 'news_2', 'plan'], array_keys( $fields ) );
		$this->assertTrue( $fields['name']->required );
		$this->assertSame( 20, $fields['name']->maxLength );
		$this->assertTrue( $fields['pin']->password );
		$this->assertTrue( $fields['about']->multiline );
		$this->assertSame( ['ng'], $fields['country']->selected );
		$this->assertTrue( $fields['tags']->multiple );
		$this->assertSame( 'weekly', $fields['news']->exportValue );
		$this->assertTrue( $fields['news']->checked );
		$this->assertSame( 'pro', $fields['plan']->value );
		$this->assertCount( 2, $fields['plan']->widgets );
		$this->assertValidPdf( $doc->output() );
	}

	public function testHtmlControlsStayStaticByDefault() : void {
		$doc = Document::create();
		$doc->html( '<input type="checkbox" checked> <select><option>One</option></select> <select multiple><option selected>A</option><option>B</option></select>' );
		$pdf = $doc->output();
		$this->assertSame( [], $doc->fields() );
		$this->assertStringNotContainsString( '/AcroForm', $pdf );
		$text = $this->pdftotext( $pdf );
		if ( null !== $text ) {
			// marks are drawn as shapes, not as characters the font lacks
			$this->assertStringNotContainsString( '?', $text );
			$this->assertStringContainsString( 'One', $text );
			$this->assertMatchesRegularExpression( '/\bA\b/', $text );
			$this->assertMatchesRegularExpression( '/\bB\b/', $text );
		}
	}

	public function testFormsInPdfA() : void {
		$doc = Document::create()->pdfA( '2b' )
			->registerFont( 'DejaVu', __DIR__ . '/fixtures/fonts/DejaVuSans-subset.ttf' )
			->setDefaultFont( 'DejaVu' );
		$doc->addPage()->textField( 'name', 20, 20, 80, 8, 'Ada' )->checkbox( 'ok', 20, 30, 5, true );
		$pdf = $doc->output();
		$this->assertValidPdf( $pdf );
		// the field font is the embedded one, and there is no NeedAppearances
		$this->assertStringNotContainsString( '/Type1', $pdf );
		$this->assertStringNotContainsString( 'NeedAppearances', $pdf );
		$this->assertMatchesRegularExpression( '/\/DR <<\/Font <<\/F1 \d+ 0 R>>>>/', $pdf );
	}
}
