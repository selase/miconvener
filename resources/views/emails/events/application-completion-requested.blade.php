<x-mail::message>
# Complete your application

Hello {{ $registration->full_name }},

Thank you for applying to **{{ $registration->event->name }}**. We have added some questions and need a little more information before reviewing your application.

Your existing application and answers are saved. Please use the link below to fill in the missing information. You do not need to register again.

<x-mail::button :url="$completionUrl">
Complete my application
</x-mail::button>

Use the email address this message was sent to. We will ask you to verify it with a code before showing your answers. This request expires in seven days; contact the organiser if you need another link.

Completing the form does not change your selected programme or fee, confirm admission, or take payment. We will email you after your application is reviewed.

Thanks,<br>
{{ $registration->event->tenant->name }}
</x-mail::message>
