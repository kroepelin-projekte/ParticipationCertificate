<?php

use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\PdfParserException;
use setasign\Fpdi\PdfParser\Type\PdfTypeException;
use setasign\Fpdi\PdfParser\CrossReference\CrossReferenceException;
use Mpdf\MpdfException;
use JetBrains\PhpStorm\NoReturn;

/**
 * Class ilParticipationCertificatePDFGenerator
 *
 * @ilCtrl_isCalledBy ilParticipationCertificatePDFGenerator: ilParticipationCertificateGUI, ilParticipationCertificateTwigParser
 */
class ilParticipationCertificatePDFGenerator
{
    public const string CMD_PDF = 'generatePDF';

    private const string AUTOLOAD_FILE = __DIR__ . '/../../vendor/autoload.php';

    private const string MPDF_FILE = __DIR__ . '/../../vendor/mpdf/mpdf/src/Mpdf.php';

    protected ilTemplate|ilGlobalTemplateInterface $tpl;

    protected ilCtrlInterface $ctrl;

    public string $temp;

    protected ilParticipationCertificatePlugin $pl;

    public function __construct()
    {
        global $DIC, $tempFile, $tempCount;

        $this->tpl = $DIC->ui()->mainTemplate();
        $this->ctrl = $DIC->ctrl();
        $this->pl = ilParticipationCertificatePlugin::getInstance();

        if ($tempCount == 0) {
            $tempFile = $this->temp = ilFileUtils::ilTempnam();
            $tempCount++;
        }
    }

    /**
     * Null if the Composer dependencies (mPDF) are installed, otherwise the message for the current user; logs the cause.
     */
    public static function getMissingDependenciesMessage(): ?string
    {
        global $DIC;

        // mPDF too, so an aborted composer install also ends here instead of in a fatal error.
        if (is_file(self::AUTOLOAD_FILE) && is_file(self::MPDF_FILE)) {
            return null;
        }

        $plugin_dir = realpath(__DIR__ . '/../..');
        $DIC->logger()->root()->error(
            'ParticipationCertificate: PDF not generated, ' . self::AUTOLOAD_FILE . ' is missing. '
            . 'Run "composer install --no-dev" in ' . $plugin_dir
        );

        $pl = ilParticipationCertificatePlugin::getInstance();
        $message = $pl->txt('print_failed_dependencies');
        if ($DIC->rbac()->system()->checkAccess('visible,read', SYSTEM_FOLDER_ID)) {
            $message .= ' ' . $pl->txt('print_failed_dependencies_admin');
        }
        return $message;
    }

    /**
     * This class is no request target: generatePDF() needs the rendered
     * certificates and is only called directly. Commands from the request are ignored.
     */
    public function executeCommand(): void
    {
    }

    /**
     * @throws CrossReferenceException
     * @throws PdfTypeException
     * @throws MpdfException
     * @throws PdfParserException
     */
    #[NoReturn]
    public function generatePDF(
        array $rendered_certificates,
        bool $print_is_asynchronous = false
    ): void {

        require_once self::AUTOLOAD_FILE;

        $mpdf = new Mpdf([
            'tempDir' => '/tmp/mpdf',
            'default_font' => 'dejavusans',
            'whitelistStreamWrappers' => ['file'],
            // a full page 1 may end inside the bottom margin; empty block ends there must not add a blank page
            'margBuffer' => 16,
        ]);

        $css = file_get_contents(
            './' . ilParticipationCertificatePlugin::PLUGIN_DIRECTORY .
            '/templates/report/Teilnahmebescheinigung.css'
        );

        $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);

        foreach ($rendered_certificates as $index => $rendered) {
            if ($index > 0) {
                $mpdf->AddPage();
            }

            $mpdf->WriteHTML($rendered, \Mpdf\HTMLParserMode::HTML_BODY);
        }

        if ($print_is_asynchronous) {
            $pdf_string = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

            echo json_encode([
                'success' => true,
                'pdf_base64' => base64_encode($pdf_string)
            ]);
            exit;
        }
        $mpdf->Output($this->pl->txt('plugin') . '.pdf', 'D');
        exit;
    }
}
