<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

/**
 * The only data an image editing provider receives: the operation, the editor's
 * instructions and the image bytes. Media identifiers, owners, file names and
 * URLs stay inside Capell.
 */
final readonly class ImageEditingRequestData
{
    public function __construct(
        public ImageDoctorRequest $request,
        public string $imageContents,
        public string $imageMimeType,
    ) {}

    /** @return array{operation: string, instructions: string, locale: ?string, model: ?string, image: array{mime_type: string, base64: string}} */
    public function toProviderPayload(): array
    {
        return [
            'operation' => $this->request->operation,
            'instructions' => $this->request->instructions,
            'locale' => $this->request->locale,
            'model' => $this->request->model,
            'image' => [
                'mime_type' => $this->imageMimeType,
                'base64' => base64_encode($this->imageContents),
            ],
        ];
    }
}
