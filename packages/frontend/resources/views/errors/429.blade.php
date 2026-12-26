@extends('errors::minimal')

@section('title', __('capell-frontend::errors.too_many_requests_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '429')
@section('message', __('capell-frontend::errors.too_many_requests_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.too_many_requests_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.too_many_requests_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
