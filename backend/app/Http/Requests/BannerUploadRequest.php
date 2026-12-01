<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/assignments/banners: ảnh banner ca thi và ảnh gốc để cắt lại. Frontend luôn xuất WebP.
 *
 * Kiểu file xét theo nội dung (không theo tên hay kiểu client khai báo) và ảnh phải đọc được kích thước.
 */
class BannerUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Quyền do middleware capability của route kiểm tra.
        return true;
    }

    public function rules(): array
    {
        $image = ['required', 'file', 'mimetypes:image/webp', 'dimensions:max_width=12000,max_height=12000'];

        return [
            'banner' => [...$image, 'max:6144'],
            'source' => [...$image, 'max:8192'],
        ];
    }

    public function messages(): array
    {
        return [
            'banner.mimetypes'  => 'Banner phải là ảnh WebP.',
            'source.mimetypes'  => 'Ảnh gốc phải là ảnh WebP.',
            'banner.dimensions' => 'Banner không đọc được hoặc có kích thước quá lớn.',
            'source.dimensions' => 'Ảnh gốc không đọc được hoặc có kích thước quá lớn.',
            'banner.max'        => 'Banner không được quá 6 MB.',
            'source.max'        => 'Ảnh gốc không được quá 8 MB.',
        ];
    }
}
