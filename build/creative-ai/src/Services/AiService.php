<?php
declare(strict_types=1);

final class AiService
{
    private ?OpenAiImageClient $openAiClient = null;
    private ?OpenAiTextClient $openAiTextClient = null;

    public function __construct(
        private readonly array $config
    ) {
        if (($this->config['provider'] ?? 'mock') === 'openai') {
            $this->openAiClient = new OpenAiImageClient(
                (string) ($this->config['openai_api_key'] ?? ''),
                (string) ($this->config['image_model'] ?? 'gpt-image-2'),
                (string) ($this->config['image_quality'] ?? 'low'),
                (string) ($this->config['output_format'] ?? 'png')
            );
            $this->openAiTextClient = new OpenAiTextClient(
                (string) ($this->config['openai_api_key'] ?? ''),
                (string) ($this->config['text_model'] ?? 'gpt-5-mini')
            );
        }
    }

    public function generateCreatives(array $job, array $item, array $inputFiles = [], array $styleReferenceFiles = [], array $logoReferenceFiles = [], ?callable $onOutputGenerated = null): array
    {
        if (($this->config['provider'] ?? 'mock') === 'openai') {
            return $this->generateOpenAiCreatives($job, $item, $inputFiles, $styleReferenceFiles, $logoReferenceFiles, $onOutputGenerated);
        }

        return $this->generateMockCreatives($job, $item, $onOutputGenerated);
    }

    private function generateOpenAiCreatives(array $job, array $item, array $inputFiles, array $styleReferenceFiles, array $logoReferenceFiles, ?callable $onOutputGenerated): array
    {
        if (!$this->openAiClient) {
            throw new RuntimeException('OpenAI client nie jest skonfigurowany.');
        }

        $input = json_decode((string) $job['input_json'], true) ?: [];
        $brief = $input['creativeBrief'] ?? [];
        $variantCount = max(1, (int) ($brief['variantCount'] ?? 1));
        $maxImagesPerJob = (int) ($this->config['openai_max_images_per_job'] ?? 0);
        if ($maxImagesPerJob > 0) {
            $variantCount = min($variantCount, $maxImagesPerJob);
        }
        $productInput = json_decode((string) $item['input_json'], true) ?: [];
        $productName = (string) ($item['product_name'] ?? $productInput['name'] ?? 'Produkt');
        $productDescription = trim((string) ($productInput['description'] ?? ''));
        $itemToken = sanitize_filename((string) $item['item_token']);
        $size = $this->imageSize($brief);
        $quality = $this->imageQuality($brief);

        $jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $job['public_token'];
        $outputDir = $jobDir . DIRECTORY_SEPARATOR . 'output' . DIRECTORY_SEPARATOR . $itemToken;
        ensure_directory($outputDir);

        $referencePath = null;
        if ((bool) ($this->config['openai_use_reference_image'] ?? true)) {
            foreach ($inputFiles as $file) {
                $path = absolute_storage_path((string) $file['path']);
                if (is_file($path)) {
                    $referencePath = $path;
                    break;
                }
            }
        }

        $styleReferencePath = null;
        foreach ($styleReferenceFiles as $file) {
            $path = absolute_storage_path((string) $file['path']);
            if (is_file($path)) {
                $styleReferencePath = $path;
                break;
            }
        }

        $logoReferencePath = null;
        foreach ($logoReferenceFiles as $file) {
            $path = absolute_storage_path((string) $file['path']);
            if (is_file($path)) {
                $logoReferencePath = $path;
                break;
            }
        }

        $referencePaths = array_values(array_filter([$referencePath, $styleReferencePath, $logoReferencePath]));

        $outputs = [];
        $generatedImages = 0;
        for ($variant = 1; $variant <= $variantCount; $variant++) {
            $rawPrompt = $this->buildOpenAiPrompt($productName, $productDescription, $brief, $variant, $referencePath !== null, $styleReferencePath !== null, $logoReferencePath !== null);
            $prompt = $this->enhanceOpenAiPrompt($rawPrompt, $productName, $brief, $variant);
            $prompt = $this->appendFormDataOverride($prompt, $productName, $productDescription, $brief);
            $imageBytes = count($referencePaths) > 0
                ? $this->openAiClient->editFromReferences($prompt, $referencePaths, $size, $quality)
                : $this->openAiClient->generateFromPrompt($prompt, $size, $quality);

            $filename = $itemToken . '_variant_' . $variant . '.png';
            $path = $outputDir . DIRECTORY_SEPARATOR . $filename;
            file_put_contents($path, $imageBytes);

            $outputs[] = [
                'variant' => $variant,
                'path' => 'storage/jobs/' . $job['public_token'] . '/output/' . $itemToken . '/' . $filename,
                'filename' => $filename,
                'mime_type' => 'image/png',
                'size_bytes' => filesize($path) ?: strlen($imageBytes),
                'prompt' => $prompt,
                'raw_prompt' => $rawPrompt,
            ];
            $generatedImages++;
            if ($onOutputGenerated !== null) {
                $onOutputGenerated(end($outputs));
            }
        }

        app_log('openai_generation_completed', [
            'job_token' => $job['public_token'],
            'item_token' => $item['item_token'],
            'generated_images' => $generatedImages,
            'model' => $this->config['image_model'] ?? 'gpt-image-2',
            'quality' => $quality,
            'size' => $size,
            'prompt_enhancer' => (bool) ($this->config['openai_use_prompt_enhancer'] ?? true),
        ]);

        return $outputs;
    }

    private function generateMockCreatives(array $job, array $item, ?callable $onOutputGenerated = null): array
    {
        $input = json_decode((string) $job['input_json'], true) ?: [];
        $brief = $input['creativeBrief'] ?? [];
        $variantCount = max(1, (int) ($brief['variantCount'] ?? 1));
        $productInput = json_decode((string) $item['input_json'], true) ?: [];
        $productName = (string) ($item['product_name'] ?? $productInput['name'] ?? 'Produkt');
        $itemToken = sanitize_filename((string) $item['item_token']);

        $jobDir = APP_JOBS . DIRECTORY_SEPARATOR . $job['public_token'];
        $outputDir = $jobDir . DIRECTORY_SEPARATOR . 'output' . DIRECTORY_SEPARATOR . $itemToken;
        ensure_directory($outputDir);

        $outputs = [];
        for ($variant = 1; $variant <= $variantCount; $variant++) {
            $filename = $itemToken . '_variant_' . $variant . '.svg';
            $path = $outputDir . DIRECTORY_SEPARATOR . $filename;
            $svg = $this->buildMockSvg($productName, $brief, $variant);
            file_put_contents($path, $svg);

            $outputs[] = [
                'variant' => $variant,
                'path' => 'storage/jobs/' . $job['public_token'] . '/output/' . $itemToken . '/' . $filename,
                'filename' => $filename,
                'mime_type' => 'image/svg+xml',
                'size_bytes' => filesize($path) ?: strlen($svg),
                'prompt' => $this->buildPromptSummary($productName, $brief, $variant),
            ];
            if ($onOutputGenerated !== null) {
                $onOutputGenerated(end($outputs));
            }
        }

        return $outputs;
    }

    private function buildMockSvg(string $productName, array $brief, int $variant): string
    {
        if ((bool) ($brief['noAdCopy'] ?? false)) {
            return $this->buildMockSvgWithoutCopy($productName, $brief, $variant);
        }

        $headline = $this->clip($this->proofreadVisibleCopy((string) ($brief['headline'] ?? 'Nagłówek reklamy')), 42);
        $benefit = $this->clip($this->proofreadVisibleCopy((string) ($brief['benefit'] ?? 'Benefit produktu')), 56);
        $cta = $this->clip($this->proofreadVisibleCopy((string) ($brief['cta'] ?? 'Sprawdź teraz')), 22);
        $offer = $this->clip($this->proofreadVisibleCopy((string) ($brief['offer'] ?? '')), 24);
        $style = (string) ($brief['visualStyle'] ?? 'premium');
        $scene = (string) ($brief['scenePreset'] ?? 'studio');
        $palette = $this->palette($variant);

        $offerBlock = $offer !== ''
            ? '<text x="72" y="650" font-size="30" font-weight="800" fill="' . $palette['accent'] . '">' . $this->escape($offer) . '</text>'
            : '';

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="1080" height="1080" viewBox="0 0 1080 1080">
  <rect width="1080" height="1080" fill="{$palette['background']}"/>
  <rect x="54" y="54" width="972" height="972" rx="34" fill="{$palette['panel']}" stroke="{$palette['line']}" stroke-width="3"/>
  <circle cx="835" cy="250" r="150" fill="{$palette['soft']}"/>
  <rect x="650" y="365" width="260" height="330" rx="28" fill="{$palette['product']}" stroke="{$palette['line']}" stroke-width="4"/>
  <rect x="685" y="420" width="190" height="84" rx="14" fill="#ffffff" opacity="0.92"/>
  <text x="780" y="472" font-size="26" text-anchor="middle" font-weight="800" fill="{$palette['ink']}">{$this->escape($productName)}</text>
  <text x="72" y="170" font-size="28" font-weight="800" fill="{$palette['accent']}">Wariant {$variant} · {$this->escape($style)} · {$this->escape($scene)}</text>
  <text x="72" y="285" font-size="64" font-weight="900" fill="{$palette['ink']}">{$this->escape($headline)}</text>
  <text x="72" y="365" font-size="34" font-weight="650" fill="{$palette['muted']}">{$this->escape($benefit)}</text>
  {$offerBlock}
  <rect x="72" y="740" width="260" height="76" rx="16" fill="{$palette['accent']}"/>
  <text x="202" y="790" font-size="30" text-anchor="middle" font-weight="900" fill="#ffffff">{$this->escape($cta)}</text>
  <text x="72" y="930" font-size="24" font-weight="700" fill="{$palette['muted']}">Mock kreacji. Tu później pojawi się wynik OpenAI gpt-image-2.</text>
</svg>
SVG;
    }

    private function buildMockSvgWithoutCopy(string $productName, array $brief, int $variant): string
    {
        $style = (string) ($brief['visualStyle'] ?? 'premium');
        $scene = (string) ($brief['scenePreset'] ?? 'studio');
        $palette = $this->palette($variant);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="1080" height="1080" viewBox="0 0 1080 1080">
  <rect width="1080" height="1080" fill="{$palette['background']}"/>
  <rect x="70" y="70" width="940" height="940" rx="34" fill="{$palette['panel']}" stroke="{$palette['line']}" stroke-width="3"/>
  <circle cx="760" cy="300" r="175" fill="{$palette['soft']}"/>
  <rect x="350" y="260" width="380" height="480" rx="36" fill="{$palette['product']}" stroke="{$palette['line']}" stroke-width="4"/>
  <rect x="400" y="340" width="280" height="128" rx="18" fill="#ffffff" opacity="0.92"/>
  <text x="540" y="410" font-size="30" text-anchor="middle" font-weight="800" fill="{$palette['ink']}">{$this->escape($productName)}</text>
  <text x="540" y="910" font-size="24" text-anchor="middle" font-weight="700" fill="{$palette['muted']}">Mock bez copy · {$this->escape($style)} · {$this->escape($scene)}</text>
</svg>
SVG;
    }

    private function buildPromptSummary(string $productName, array $brief, int $variant): string
    {
        return sprintf(
            'Produkt: %s. Cel: %s. Placement: %s. Styl: %s. Sceneria: %s. Wariant: %d. Nagłówek: %s. Podtytuł: %s. Benefit: %s. CTA: %s.',
            $productName,
            (string) ($brief['campaignGoal'] ?? ''),
            (string) ($brief['placement'] ?? ''),
            (string) ($brief['visualStyle'] ?? ''),
            (string) ($brief['scenePreset'] ?? ''),
            $variant,
            $this->proofreadVisibleCopy((string) ($brief['headline'] ?? '')),
            $this->proofreadVisibleCopy((string) ($brief['subtitle'] ?? '')),
            $this->proofreadVisibleCopy((string) ($brief['benefit'] ?? '')),
            $this->proofreadVisibleCopy((string) ($brief['cta'] ?? ''))
        );
    }

    private function buildOpenAiPrompt(string $productName, string $productDescription, array $brief, int $variant, bool $hasReference, bool $hasStyleReference, bool $hasLogoReference): string
    {
        $noAdCopy = (bool) ($brief['noAdCopy'] ?? false);
        $headline = $this->proofreadVisibleCopy(trim((string) ($brief['headline'] ?? '')));
        $benefit = $this->proofreadVisibleCopy(trim((string) ($brief['benefit'] ?? '')));
        $cta = $this->proofreadVisibleCopy(trim((string) ($brief['cta'] ?? '')));
        $offer = $this->proofreadVisibleCopy(trim((string) ($brief['offer'] ?? '')));
        $brandColors = trim((string) ($brief['brandColors'] ?? ''));
        $customInstructions = trim((string) ($brief['customInstructions'] ?? ''));
        $subtitle = $this->proofreadVisibleCopy(trim((string) ($brief['subtitle'] ?? '')));
        if ($subtitle === '') {
            $subtitle = $this->proofreadVisibleCopy($this->extractSubtitleInstruction($customInstructions));
        }
        $preservePackaging = (bool) ($brief['preservePackaging'] ?? true);
        $fashionEditorialMode = $this->isFashionEditorialMode($productName, $brief);

        if ($noAdCopy) {
            $headline = '';
            $benefit = '';
            $cta = '';
            $offer = '';
            $subtitle = '';
        }

        $referenceInstruction = $hasReference
            ? implode(' ', [
                'Input image 1 is the product reference. Use it as the exact product identity.',
                'Use the product reference for the physical product only: shape, proportions, material, color, texture, packaging only when the product is truly packaged, and other real object details.',
                $preservePackaging
                    ? 'If the product has real packaging, preserve its printed label, logo, typography, color blocks, package markings, and existing package text as part of the physical product. Do not blank, redesign, simplify, repaint, or replace the product label.'
                    : 'You may simplify packaging details only if the user explicitly wants a clean product visual, but keep the product identity recognizable.',
                'Do not copy any existing ad layout, floating text overlay, product title, SKU, price, color label, feature bullets, icons, badges, CTA buttons, catalog panels, website UI, or promotional text from the reference image as separate advertising copy outside the product packaging.',
                'Do not invent a different package, do not change the brand, do not replace the product with a generic container, and do not add false claims.',
                'You may place the product into a polished advertising scene, improve lighting, add background props related to the product, and compose the ad around it.',
            ])
            : 'Create a realistic product advertising composition for the named product.';

        $nextInputIndex = $hasReference ? 2 : 1;
        $styleReferenceLabel = 'Input image ' . $nextInputIndex;
        $styleReferenceInstruction = $hasStyleReference
            ? implode(' ', [
                $styleReferenceLabel . ' is a style reference from existing brand posts.',
                'Use it only for visual direction: layout rhythm, composition style, color palette, typography mood, contrast, spacing, background treatment, and overall brand feel.',
                'Do not copy any product, logo, person, claim, exact text, price, promotion, or offer from the style reference unless it is also provided in this prompt.',
                'The product reference and product name are authoritative for what product must appear in the final image.',
            ])
            : '';
        if ($hasStyleReference) {
            $nextInputIndex++;
        }

        $logoReferenceLabel = 'Input image ' . $nextInputIndex;
        $logoReferenceInstruction = $hasLogoReference
            ? implode(' ', [
                $logoReferenceLabel . ' is the brand logo reference.',
                'Use it to understand the brand mark, proportions, colors, and typography.',
                'If a logo is appropriate for the selected layout, place it cleanly as a small brand element with enough margin and contrast.',
                'Do not turn the logo into the product, do not use it as a large background pattern, do not distort it, and do not invent a different logo.',
                'If the logo contains readable text, keep it sharp and do not add extra logo text.',
            ])
            : '';

        $copyLines = [];
        if ($headline !== '') {
            $copyLines[] = 'Mandatory Headline: "' . $headline . '"';
        }
        if ($subtitle !== '') {
            $copyLines[] = 'Mandatory Subtitle: "' . $subtitle . '"';
        }
        if ($benefit !== '') {
            $copyLines[] = 'Mandatory Benefit: "' . $benefit . '"';
        }
        if ($cta !== '') {
            $copyLines[] = 'Mandatory CTA button: "' . $cta . '"';
        }
        if ($offer !== '') {
            $copyLines[] = 'Mandatory Offer text: "' . $offer . '"';
        }
        $hasCopy = !$noAdCopy && count($copyLines) > 0;

        $copyInstruction = $hasCopy
            ? implode("\n", array_merge([
                'MANDATORY COPY CONTRACT:',
                'The mandatory copy below is the only source of visible advertising text, except for the provided brand logo.',
                'Product name, XML title, SKU, price, color, category, feature bullets, source image text, and style reference text are metadata only and must not be rendered as separate ad copy unless repeated below.',
                'This rule does not remove real text printed on the physical product packaging. Packaging label text may remain on the product, but must not become headline, CTA, badge, bullet list, or separate layout copy.',
                'The final image must include every text element below exactly as written after the typo QA rule.',
                'Do not omit, paraphrase, translate, shorten, replace, or invent alternatives.',
                'Preserve Polish characters exactly: ą, ć, ę, ł, ń, ó, ś, ź, ż.',
                'Typo QA rule: before rendering, proofread every visible overlay text. Fix only obvious accidental typos in common non-brand words, for example "campning" must become "camping" and "promocjia" must become "promocja". Do not alter brand names, product names, registered names, URLs, SKUs, logos, or physical packaging text.',
            ], $copyLines))
                . "\n" . 'The image is invalid if any mandatory copy is missing, unreadable, visibly misspelled, translated, or replaced by similar wording.'
            : 'NO AD COPY CONTRACT: do not add headline, benefit, CTA, offer, captions, badges, slogans, prices, promotional claims, random words, mock UI text, or decorative typography. Create a clean product visual focused on the product, logo if provided, and photorealistic background only.';

        $colorInstruction = $brandColors !== ''
            ? 'Brand colors: use this palette as the main visual direction: ' . $brandColors . '. Do not introduce unrelated accent colors. If the brand palette is pink and black, avoid green, blue, orange, beige, or other off-brand accents unless explicitly requested.'
            : 'Color requirements: infer colors from the reference product, packaging, and brand context. Keep the palette coherent and avoid random accent colors that do not match the product or brand.';

        $layoutInstruction = $hasCopy
            ? 'Layout requirements: this is an advertising creative, not only a product lifestyle photo. Include a designed ad layer with the brand/logo if available, all mandatory copy, and a clear CTA button when CTA text is provided. Leave comfortable margins, keep the product dominant, keep text blocks separate from the product label, and use strong contrast.'
            : 'Layout requirements: keep the product dominant, use a clean background or scene, leave comfortable margins, and do not create empty text containers or button shapes.';

        $photorealismInstruction = implode(' ', [
            'Photorealism requirements: every physical element in the generated image must look like a real photograph.',
            'The product, packaging, background, room or outdoor scene, props, surfaces, shadows, reflections, hands, faces, people, clothing, food, liquids, plants, and any other non-copy elements must be photorealistic with natural lighting and believable materials.',
            'Do not make products, people, backgrounds, or props look like 3D renders, cartoons, vector art, illustrations, stickers, plastic mockups, or AI-fantasy objects.',
            'Only the advertising graphic layer, such as provided copy, CTA shape, badges, or layout elements, may look designed rather than photographed.',
        ]);
        $fashionEditorialInstruction = $fashionEditorialMode
            ? implode(' ', [
                'Fashion/editorial safety and styling requirements:',
                'This is a standard ecommerce fashion advertisement for clothing.',
                'If a person is shown, depict an adult model only, in a neutral commercial fashion pose, with non-sexual framing and normal catalog/editorial styling.',
                'Focus on the garment, fabric, cut, color, stitching, silhouette, outfit styling, lighting, and brand mood, not on the body.',
                'Avoid nudity, lingerie styling, underwear visibility, erotic mood, seductive posing, bedroom/intimate context, emphasis on cleavage/chest/hips/buttocks, body-part closeups, wet skin, transparent fabric emphasis, or voyeuristic camera angles.',
                'Use full-body or three-quarter framing, mannequin, hanger, flat lay, or neutral studio/lifestyle editorial composition when that is safer for the garment.',
                'For dresses with straps or a modest neckline, present them as normal clothing design details without sexual emphasis.',
            ])
            : '';

        $outputInstruction = $hasCopy
            ? 'Output requirements: square ad when placement is Meta Feed, clean premium composition, product and all mandatory copy must be visible and readable at thumbnail size.'
            : 'Output requirements: square ad when placement is Meta Feed, clean premium composition, product must be clearly visible at thumbnail size, no advertising text.';
        $additionalInstructions = '';
        if ($customInstructions !== '') {
            $additionalInstructions = $noAdCopy
                ? 'Additional non-copy instructions: ' . $customInstructions . ' Treat any headline, subtitle, CTA, offer, promo, badge, caption, or other ad-copy request in these additional instructions as inactive because no_ad_copy is true.'
                : 'Additional instructions: ' . $customInstructions;
        }

        return implode("\n", array_filter([
            'Create one finished ecommerce advertising creative for a performance campaign.',
            $referenceInstruction,
            $styleReferenceInstruction,
            $logoReferenceInstruction,
            'Product identity metadata, not visible ad text: ' . $productName . '. Do not render this product name as a headline, title, label, badge, or product card text unless it appears in the mandatory copy contract.',
            $productDescription !== '' ? 'Product description metadata, not visible ad text: ' . $productDescription . '. Use it only to understand the product, benefits, audience, usage, material, variant, and constraints. Do not render this description as visible copy unless repeated in the mandatory copy contract.' : '',
            'Campaign goal: ' . (string) ($brief['campaignGoal'] ?? 'ctr'),
            'Placement: ' . (string) ($brief['placement'] ?? 'meta_feed'),
            'Canvas/aspect ratio: ' . (string) ($brief['aspectRatio'] ?? '1:1'),
            'Visual style: ' . (string) ($brief['visualStyle'] ?? 'premium'),
            'Scene preset: ' . (string) ($brief['scenePreset'] ?? 'studio'),
            'Variant number: ' . $variant,
            'no_ad_copy: ' . ($noAdCopy ? 'true' : 'false'),
            $colorInstruction,
            $photorealismInstruction,
            $fashionEditorialInstruction,
            $copyInstruction,
            $layoutInstruction,
            'Text requirements: no malformed text, no extra unreadable copy, no random letters, no duplicated CTA, no misspelled Polish characters, no glaring spelling mistakes in common words. If a camping theme appears, spell it "camping", never "campning". Do not generate random advertising text. Do not add ad text beyond mandatory copy unless explicitly requested. Keep real product-packaging text only where it is physically printed on the product/package. If no copy is provided, generate no advertising text at all.',
            $outputInstruction,
            $additionalInstructions,
        ]));
    }

    private function enhanceOpenAiPrompt(string $rawPrompt, string $productName, array $brief, int $variant): string
    {
        if (!(bool) ($this->config['openai_use_prompt_enhancer'] ?? true)) {
            return $rawPrompt;
        }

        if (!$this->openAiTextClient) {
            throw new RuntimeException('OpenAI prompt enhancer nie jest skonfigurowany.');
        }

        $instructions = implode("\n", [
            'Jesteś prompt enhancerem dla profesjonalnych kreacji reklamowych ecommerce generowanych przez model obrazowy.',
            'Zwróć wyłącznie gotowy finalny prompt do modelu obrazowego. Nie opisuj procesu, nie dodawaj komentarzy, nie używaj Markdown.',
            'Limit długości finalnego promptu: maksymalnie ' . (int) ($this->config['prompt_enhancer_max_chars'] ?? 2000) . ' znaków.',
            'Jeżeli prompt jest za długi, skracaj najpierw opis scenerii, oświetlenia i materiałów. Nigdy nie skracaj, nie usuwaj ani nie parafrazuj obowiązkowego copy.',
            'Rozbuduj brief w precyzyjny prompt wizualny: kompozycja, hierarchia tekstu, styl, sceneria, oświetlenie, materiały, czytelność, negatywne instrukcje.',
            'Nie dodawaj nowych claimów, promocji, cen, obietnic, marek, logo ani tekstów reklamowych poza tymi, które są jawnie podane w danych.',
            'Zachowaj wszystkie twarde ograniczenia z danych wejściowych. Nie osłabiaj zakazów dotyczących produktu, logo, referencji stylu, kolorów marki, fotorealizmu i tekstów.',
            'Jeżeli raw prompt zawiera sekcję MANDATORY COPY CONTRACT, zachowaj cały kontrakt copy znak w znak albo wzmocnij go bez zmieniania żadnego obowiązkowego tekstu.',
            'Nie zamieniaj obowiązkowych tekstów na sugestie. Nagłówek, podtytuł, benefit, CTA i oferta oznaczone jako mandatory muszą pozostać obowiązkowe w finalnym obrazie.',
            'Przed zwróceniem finalnego promptu dodaj jasną kontrolę jakości tekstu: model obrazowy ma poprawić tylko oczywiste literówki w zwykłych słowach, np. "campning" na "camping" i "promocjia" na "promocja". Nie wolno zmieniać marek, nazw produktów, SKU, URL-i, logo ani tekstu fizycznie nadrukowanego na opakowaniu.',
            'Nie używaj nazwy produktu, tytułu XML, ceny, koloru, SKU, kategorii, bulletów ani tekstów widocznych na zdjęciach jako osobnego copy reklamowego, chyba że ten sam tekst występuje w MANDATORY COPY CONTRACT.',
            'Nie usuwaj ani nie czyść tekstów, logo i etykiet fizycznie nadrukowanych na opakowaniu produktu. Te elementy są częścią produktu, nie osobnym copy reklamowym.',
            'Jeżeli prompt dotyczy mody, odzieży lub zawiera fashion_editorial_mode=true, utrzymaj neutralny język komercyjny: dorosła modelka, manekin, flat lay albo wieszak; fokus na ubraniu, kroju, tkaninie, kolorze i stylizacji; bez seksualizacji pozy, kadru, ciała albo kontekstu.',
            'Jeżeli raw prompt zawiera NO AD COPY CONTRACT albo no_ad_copy: true, finalny prompt ma nadal twardo zakazywać tekstów reklamowych, przycisków CTA, badge’y i losowych napisów.',
            'Jeśli dane wejściowe mówią, że nie ma copy, prompt końcowy ma nadal zakazywać dodawania tekstów reklamowych.',
            'Jeśli dane wejściowe zawierają obrazy wejściowe, zachowaj ich role i kolejność dokładnie tak, jak opisano.',
            'Pisz finalny prompt po angielsku, ale wszystkie podane polskie teksty reklamowe zostaw po polsku. Nie parafrazuj ich; dopuszczalna jest tylko korekta oczywistej przypadkowej literówki w zwykłym słowie zgodnie z kontrolą jakości tekstu.',
        ]);

        $input = json_encode([
            'task' => 'Enhance this raw image-generation prompt into one final prompt for gpt-image-2.',
            'product_name' => $productName,
            'variant' => $variant,
            'creative_brief' => $brief,
            'raw_prompt' => $rawPrompt,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $maxOutputTokens = max(300, (int) ($this->config['prompt_enhancer_max_output_tokens'] ?? 900));
        $maxPromptChars = max(1200, (int) ($this->config['prompt_enhancer_max_chars'] ?? 2000));
        try {
            $enhancedPrompt = $this->openAiTextClient->enhanceImagePrompt($instructions, (string) $input, $maxOutputTokens);
        } catch (Throwable $error) {
            app_log('openai_prompt_enhancer_fallback', [
                'product_name' => $productName,
                'variant' => $variant,
                'raw_length' => mb_strlen($rawPrompt),
                'model' => $this->config['text_model'] ?? 'gpt-5-mini',
                'message' => $error->getMessage(),
            ]);

            return $rawPrompt;
        }
        if (!$this->enhancedPromptPreservesCopyContract($enhancedPrompt, $rawPrompt)) {
            app_log('openai_prompt_enhancer_contract_fallback', [
                'product_name' => $productName,
                'variant' => $variant,
                'raw_length' => mb_strlen($rawPrompt),
                'enhanced_length' => mb_strlen($enhancedPrompt),
                'reason' => 'mandatory_copy_missing_or_contract_missing',
            ]);

            return $rawPrompt;
        }

        $enhancedPrompt = $this->enforceEnhancedPromptLimit($enhancedPrompt, $rawPrompt, $maxPromptChars);

        app_log('openai_prompt_enhanced', [
            'product_name' => $productName,
            'variant' => $variant,
            'raw_length' => mb_strlen($rawPrompt),
            'enhanced_length' => mb_strlen($enhancedPrompt),
            'model' => $this->config['text_model'] ?? 'gpt-5-mini',
        ]);

        return $enhancedPrompt;
    }

    private function appendFormDataOverride(string $prompt, string $productName, string $productDescription, array $brief): string
    {
        $noAdCopy = (bool) ($brief['noAdCopy'] ?? false);
        $customInstructions = trim((string) ($brief['customInstructions'] ?? ''));
        $subtitle = $noAdCopy ? '' : $this->proofreadVisibleCopy(trim((string) ($brief['subtitle'] ?? '')));
        if (!$noAdCopy && $subtitle === '') {
            $subtitle = $this->proofreadVisibleCopy($this->extractSubtitleInstruction($customInstructions));
        }
        $preservePackaging = (bool) ($brief['preservePackaging'] ?? true);
        $fashionEditorialMode = $this->isFashionEditorialMode($productName, $brief);

        $copyLines = [];
        foreach ([
            'headline' => $this->proofreadVisibleCopy(trim((string) ($brief['headline'] ?? ''))),
            'subtitle' => $subtitle,
            'benefit' => $this->proofreadVisibleCopy(trim((string) ($brief['benefit'] ?? ''))),
            'cta' => $this->proofreadVisibleCopy(trim((string) ($brief['cta'] ?? ''))),
            'offer' => $this->proofreadVisibleCopy(trim((string) ($brief['offer'] ?? ''))),
        ] as $label => $value) {
            if (!$noAdCopy && $value !== '') {
                $copyLines[] = $label . ': "' . $value . '"';
            }
        }

        $copyContract = $noAdCopy
            ? 'no_ad_copy=true. Do not render any ad text, CTA, badge, headline, product title, price, color label, feature bullet, SKU, category, or text copied from XML/reference images.'
            : 'visible_ad_copy_allowed_only_from_form: ' . (count($copyLines) > 0 ? implode('; ', $copyLines) : 'none provided');
        $brandColors = trim((string) ($brief['brandColors'] ?? ''));
        $brandLine = $brandColors !== ''
            ? 'brand_colors_from_form: "' . $brandColors . '". These colors override XML/reference/random accent colors.'
            : 'brand_colors_from_form: not provided. Use product/logo colors only; do not invent unrelated accent colors.';

        return trim($prompt) . "\n\n" . implode("\n", [
            'FORM DATA OVERRIDE - highest priority:',
            'Product identity metadata only, not visible copy: "' . $productName . '".',
            $productDescription !== '' ? 'Product description metadata only, not visible copy: "' . $productDescription . '".' : '',
            'XML title, product name, SKU, price, color, category, feature bullets, source-image text, and style-reference text must not appear as separate visible ad copy unless repeated in visible_ad_copy_allowed_only_from_form.',
            $preservePackaging
                ? 'Do preserve real logos, labels, typography, and text physically printed on the product packaging. Do not blank or redesign the package label.'
                : 'Product packaging details may be simplified only if product identity stays recognizable.',
            $fashionEditorialMode
                ? 'fashion_editorial_mode=true. Treat clothing as a normal commercial garment. Use adult model/mannequin/flat lay/hanger with neutral non-sexual fashion framing. Focus on garment cut, fabric, color and styling. Do not emphasize cleavage, body parts, nudity, underwear, erotic mood, seductive pose, or intimate context.'
                : 'fashion_editorial_mode=false.',
            $copyContract,
            $brandLine,
            'final_text_quality_gate: Proofread all visible overlay text before rendering. Correct only obvious accidental typos in common non-brand words, e.g. "campning" -> "camping" and "promocjia" -> "promocja". Keep brand names, product names, registered names, URLs, SKUs, logos, and physical packaging text unchanged. The image is invalid if a visible overlay contains a glaring typo or random letters.',
            'If this override conflicts with any earlier prompt text, this override wins.',
        ]);
    }

    private function enhancedPromptPreservesCopyContract(string $enhancedPrompt, string $rawPrompt): bool
    {
        if (str_contains($rawPrompt, 'NO AD COPY CONTRACT:')) {
            return str_contains($enhancedPrompt, 'NO AD COPY')
                || str_contains($enhancedPrompt, 'no advertising text')
                || str_contains($enhancedPrompt, 'do not add headline');
        }

        $mandatoryCopy = $this->extractMandatoryCopyValues($rawPrompt);
        if (count($mandatoryCopy) === 0) {
            return true;
        }

        foreach ($mandatoryCopy as $value) {
            if (!str_contains($enhancedPrompt, $value)) {
                return false;
            }
        }

        $metadataBlockers = [
            'Product name, XML title, SKU, price, color, category, feature bullets, source image text, and style reference text are metadata only',
            'metadata only',
            'must not be rendered as ad copy',
            'do not render',
        ];

        foreach ($metadataBlockers as $blocker) {
            if (str_contains($enhancedPrompt, $blocker)) {
                return true;
            }
        }

        return false;
    }

    private function extractMandatoryCopyValues(string $rawPrompt): array
    {
        preg_match_all('/^Mandatory [^:]+: "(.+)"$/um', $rawPrompt, $matches);

        return array_values(array_filter(array_map('trim', $matches[1] ?? [])));
    }

    private function enforceEnhancedPromptLimit(string $enhancedPrompt, string $rawPrompt, int $maxPromptChars): string
    {
        $enhancedPrompt = trim($enhancedPrompt);
        if (mb_strlen($enhancedPrompt) <= $maxPromptChars) {
            return $enhancedPrompt;
        }

        if (str_contains($rawPrompt, 'MANDATORY COPY CONTRACT:') || str_contains($rawPrompt, 'NO AD COPY CONTRACT:')) {
            app_log('openai_prompt_enhancer_over_limit_fallback', [
                'enhanced_length' => mb_strlen($enhancedPrompt),
                'max_chars' => $maxPromptChars,
                'reason' => 'contract_prompt_not_truncated',
            ]);

            return $rawPrompt;
        }

        app_log('openai_prompt_enhancer_truncated', [
            'enhanced_length' => mb_strlen($enhancedPrompt),
            'max_chars' => $maxPromptChars,
        ]);

        return rtrim(mb_substr($enhancedPrompt, 0, $maxPromptChars - 1));
    }

    private function extractSubtitleInstruction(string $customInstructions): string
    {
        if ($customInstructions === '') {
            return '';
        }

        foreach (preg_split('/\R/u', $customInstructions) ?: [] as $line) {
            if (preg_match('/^\s*podtytu[lł]\s*:\s*(.+?)\s*$/iu', $line, $matches)) {
                return trim((string) $matches[1]);
            }
        }

        if (preg_match('/podtytu[lł]\s*:\s*([^.;\r\n]+)/iu', $customInstructions, $matches)) {
            return trim((string) $matches[1]);
        }

        return '';
    }

    private function isFashionEditorialMode(string $productName, array $brief): bool
    {
        $visualStyle = (string) ($brief['visualStyle'] ?? '');
        $scenePreset = (string) ($brief['scenePreset'] ?? '');
        if ($visualStyle === 'fashion_editorial' || $scenePreset === 'fashion_editorial') {
            return true;
        }

        $haystack = mb_strtolower(implode(' ', [
            $productName,
            (string) ($brief['customInstructions'] ?? ''),
            (string) ($brief['scenePreset'] ?? ''),
            (string) ($brief['visualStyle'] ?? ''),
        ]), 'UTF-8');

        $fashionTerms = [
            'sukienka',
            'suknia',
            'spódnica',
            'spodnie',
            'jeans',
            'koszula',
            'bluzka',
            'top',
            't-shirt',
            'tshirt',
            'sweter',
            'marynarka',
            'płaszcz',
            'kurtka',
            'kombinezon',
            'odzież',
            'ubranie',
            'moda',
            'dress',
            'skirt',
            'shirt',
            'blouse',
            'jacket',
            'coat',
            'fashion',
            'clothing',
            'garment',
        ];

        foreach ($fashionTerms as $term) {
            if (str_contains($haystack, $term)) {
                return true;
            }
        }

        return false;
    }

    private function imageSize(array $brief): string
    {
        $placement = (string) ($brief['placement'] ?? 'meta_feed');
        $resolution = (string) ($brief['resolution'] ?? '1K');
        $orientation = match ($placement) {
            'meta_story' => 'portrait',
            'google_display' => 'landscape',
            default => 'square',
        };

        $sizes = [
            '1K' => [
                'square' => '1024x1024',
                'portrait' => '1024x1536',
                'landscape' => '1536x1024',
            ],
            '2K' => [
                'square' => '2048x2048',
                'portrait' => '1152x2048',
                'landscape' => '2048x1152',
            ],
            '4K' => [
                'square' => '2880x2880',
                'portrait' => '2160x3840',
                'landscape' => '3840x2160',
            ],
        ];

        return $sizes[$resolution][$orientation] ?? $sizes['1K'][$orientation];
    }

    private function imageQuality(array $brief): string
    {
        $quality = (string) ($brief['imageQuality'] ?? ($this->config['image_quality'] ?? 'medium'));

        return in_array($quality, ['low', 'medium', 'high'], true) ? $quality : 'medium';
    }

    private function palette(int $variant): array
    {
        $palettes = [
            ['background' => '#f4f1ec', 'panel' => '#fffdf8', 'line' => '#d8d0c4', 'soft' => '#dceeea', 'product' => '#f6d9b7', 'accent' => '#0f766e', 'ink' => '#172326', 'muted' => '#647078'],
            ['background' => '#eef3f8', 'panel' => '#ffffff', 'line' => '#cbd5e1', 'soft' => '#ffe8b7', 'product' => '#c7ddff', 'accent' => '#315f9d', 'ink' => '#172033', 'muted' => '#5c6778'],
            ['background' => '#f8f3f0', 'panel' => '#ffffff', 'line' => '#ded2ca', 'soft' => '#e7f0d3', 'product' => '#f2c6c2', 'accent' => '#9f3f2f', 'ink' => '#261b19', 'muted' => '#715f59'],
        ];

        return $palettes[($variant - 1) % count($palettes)];
    }

    private function proofreadVisibleCopy(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $replacements = [
            'campning' => 'camping',
            'campnig' => 'camping',
            'campping' => 'camping',
            'campingg' => 'camping',
            'promocjia' => 'promocja',
        ];

        foreach ($replacements as $typo => $correction) {
            $value = preg_replace_callback(
                '/\b' . preg_quote($typo, '/') . '\b/iu',
                fn (array $matches): string => $this->matchCopyCase((string) $matches[0], $correction),
                $value
            ) ?? $value;
        }

        return $value;
    }

    private function matchCopyCase(string $source, string $replacement): string
    {
        if (mb_strtoupper($source, 'UTF-8') === $source) {
            return mb_strtoupper($replacement, 'UTF-8');
        }

        $first = mb_substr($source, 0, 1, 'UTF-8');
        $rest = mb_substr($source, 1, null, 'UTF-8');
        if (mb_strtoupper($first, 'UTF-8') === $first && mb_strtolower($rest, 'UTF-8') === $rest) {
            return mb_strtoupper(mb_substr($replacement, 0, 1, 'UTF-8'), 'UTF-8')
                . mb_substr($replacement, 1, null, 'UTF-8');
        }

        return $replacement;
    }

    private function clip(string $value, int $limit): string
    {
        $value = trim($value);
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, $limit - 1)) . '…';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
