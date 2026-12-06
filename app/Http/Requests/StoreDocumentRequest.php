<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file'          => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
            'document_type' => ['required', 'string', 'max:100'],
            'task_id'       => ['nullable', 'integer', 'exists:tasks,id'],
            'expiry_date'   => ['nullable', 'date', 'after:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required'          => 'একটি ডকুমেন্ট ফাইল আপলোড করুন।',
            'file.max'               => 'ফাইলের সাইজ সর্বোচ্চ ১০ মেগাবাইট হতে পারবে।',
            'file.mimes'             => 'শুধুমাত্র PDF, JPG, JPEG, PNG অথবা WEBP ফাইল গ্রহণযোগ্য।',
            'document_type.required' => 'ডকুমেন্টের ধরন উল্লেখ করুন (যেমন: NID, Passport)।',
            'task_id.exists'         => 'নির্বাচিত টাস্কটি পাওয়া যায়নি।',
            'expiry_date.after'      => 'মেয়াদোত্তীর্ণের তারিখ আজকের পরের হতে হবে।',
        ];
    }
}
