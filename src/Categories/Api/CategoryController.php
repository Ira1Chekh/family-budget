<?php

declare(strict_types=1);

namespace App\Categories\Api;

use App\Categories\Api\Requests\CreateCategoryRequest;
use App\Categories\Application\Command\CreateCategoryCommand;
use App\Categories\Application\Port\Out\CategoryView;
use App\Categories\Application\Services\CategoryQueryService;
use App\Categories\Application\Services\CategoryService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

final class CategoryController
{
    public function __construct(
        private CategoryService $categoryService,
        private CategoryQueryService $categoryQueryService,
    )
    {
    }

    #[Route('/categories', name: 'category_save', methods: ['POST'])]
    public function save(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)]
        CreateCategoryRequest $request
    ): JsonResponse
    {
        $command = new CreateCategoryCommand(
            name: $request->name
        );
        $categoryId = $this->categoryService->create($command);

        return new JsonResponse(['id' => $categoryId->toString()], Response::HTTP_CREATED);
    }

    #[Route('/categories', name: 'category_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(array_map(
            static fn (CategoryView $category): array => ['id' => $category->categoryId, 'name' => $category->name],
            $this->categoryQueryService->all(),
        ));
    }
}
