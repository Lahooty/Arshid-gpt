<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Url;

enum UrlPatternKey: string
{
    case PAGE = 'page';
    case BLOG = 'blog';
    case BLOG_POST = 'blog_post';
    case BLOG_CATEGORY_ROOT = 'blog_category_root';
    case BLOG_CATEGORY = 'blog_category';
    case BLOG_TAG_ROOT = 'blog_tag_root';
    case BLOG_TAG = 'blog_tag';
    case SHOP = 'shop';
    case PRODUCT = 'product';
    case PRODUCT_CATEGORY_ROOT = 'product_category_root';
    case PRODUCT_CATEGORY = 'product_category';
    case PRODUCT_BRAND_ROOT = 'product_brand_root';
    case PRODUCT_BRAND = 'product_brand';
    case PRODUCT_TAG_ROOT = 'product_tag_root';
    case PRODUCT_TAG = 'product_tag';

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            self::PAGE->value => '/{slug}',
            self::BLOG->value => '/blog',
            self::BLOG_POST->value => '/blog/{slug}',
            self::BLOG_CATEGORY_ROOT->value => '/blog/category',
            self::BLOG_CATEGORY->value => '/blog/category/{slug}',
            self::BLOG_TAG_ROOT->value => '/blog/tag',
            self::BLOG_TAG->value => '/blog/tag/{slug}',
            self::SHOP->value => '/shop',
            self::PRODUCT->value => '/shop/product/{slug}',
            self::PRODUCT_CATEGORY_ROOT->value => '/shop/category',
            self::PRODUCT_CATEGORY->value => '/shop/category/{slug}',
            self::PRODUCT_BRAND_ROOT->value => '/shop/brand',
            self::PRODUCT_BRAND->value => '/shop/brand/{slug}',
            self::PRODUCT_TAG_ROOT->value => '/shop/tag',
            self::PRODUCT_TAG->value => '/shop/tag/{slug}',
        ];
    }

    public function isCommerce(): bool
    {
        return in_array($this, [
            self::SHOP,
            self::PRODUCT,
            self::PRODUCT_CATEGORY_ROOT,
            self::PRODUCT_CATEGORY,
            self::PRODUCT_BRAND_ROOT,
            self::PRODUCT_BRAND,
            self::PRODUCT_TAG_ROOT,
            self::PRODUCT_TAG,
        ], true);
    }
}
