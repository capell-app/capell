@extends('errors::minimal')

@section('title', __('capell-frontend::errors.unauthorized_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '401')
@section('message', __('capell-frontend::errors.unauthorized_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.unauthorized_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.unauthorized_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
