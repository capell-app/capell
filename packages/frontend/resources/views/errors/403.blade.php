@extends('errors::minimal')

@section('title', __('capell-frontend::errors.forbidden_title'))
@section('code', '403')
{{-- Laravel's stock "This action is unauthorized." is framework wording, so it never reaches the visitor. --}}
@php($forbiddenMessage = trim((string) $exception->getMessage()))
@section('message', ($forbiddenMessage === '' || in_array($forbiddenMessage, ['This action is unauthorized.', __('This action is unauthorized.')], true)) ? __('capell-frontend::errors.forbidden_message') : $forbiddenMessage)
@section('headline', __('capell-frontend::errors.forbidden_headline'))
@section('description', __('capell-frontend::errors.forbidden_description'))
